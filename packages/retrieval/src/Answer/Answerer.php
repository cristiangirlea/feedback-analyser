<?php

declare(strict_types=1);

namespace Citable\Retrieval\Answer;

use Citable\Retrieval\Corpus;
use Citable\Retrieval\Exceptions\InvalidBudget;
use Citable\Retrieval\Exceptions\InvalidConfiguration;
use Citable\Retrieval\Exceptions\InvalidQuery;
use Citable\Retrieval\Exceptions\InvalidThreshold;
use Citable\Retrieval\Exceptions\SearchFailed;
use Citable\Retrieval\Internal\CheckedAnswer;
use Citable\Retrieval\Internal\FusedSearch;
use Citable\Retrieval\Internal\Row;
use Citable\Retrieval\Internal\RunsStatements;
use Citable\Retrieval\Internal\SearchContext;
use Citable\Retrieval\Internal\Text;
use Citable\Retrieval\Mode;
use Citable\Retrieval\Record\AnswerRecord;
use Citable\Retrieval\Record\AnswerRecorder;
use Citable\Retrieval\Retriever;
use Citable\Retrieval\SearchResult;
use Citable\Retrieval\Settings;
use Illuminate\Database\QueryException;
use PDOException;

final readonly class Answerer
{
    use RunsStatements;

    public function __construct(
        private Retriever $retriever,
        private AnswerRecorder $recorder,
        private Settings $settings = new Settings,
        private ?Writer $writer = null,
    ) {}

    public function answer(Corpus $corpus, #[\SensitiveParameter] AnswerRequest $request): Answer
    {
        $writer = $this->writer ?? throw new InvalidConfiguration('An answer needs a writer bound as '.Writer::class.'.');
        $budget = $request->writerBudgetMilliseconds ?? $this->settings->answerTimeoutMilliseconds;
        if ($budget < 1 || $budget > Settings::MAX_TIMEOUT_MILLISECONDS) {
            throw new InvalidBudget('A writer budget is between 1 and '.Settings::MAX_TIMEOUT_MILLISECONDS.' milliseconds.');
        }
        if (! Text::storable($request->question) || mb_strlen($request->question, 'UTF-8') > $this->settings->maxQueryLength || Text::blank($request->question)) {
            throw new InvalidQuery('A question needs non-blank UTF-8 text within the query length limit and without NUL characters.');
        }
        $threshold = $request->threshold;
        if ($request->search->mode === Mode::Keyword) {
            if ($threshold !== null) {
                throw new InvalidThreshold('A keyword search takes no threshold.');
            }
        } elseif ($threshold === null || ! is_finite($threshold)) {
            throw new InvalidThreshold('An answer in this mode needs a finite threshold.');
        }

        [$search, $context] = $this->retriever->searchWithContext($corpus, $request->search);
        $outcome = match (true) {
            $search->isEmpty() => AnswerOutcome::NothingFound,
            $threshold !== null && ($search->decidingScore === null || $search->decidingScore < $threshold) => AnswerOutcome::BelowThreshold,
            default => AnswerOutcome::Answered,
        };

        // A failed answer must leave the completed search and its record intact.
        $work = function () use ($context, $search, $outcome, $request, $writer, $budget): Answer {
            $connection = $context->connection;
            $spent = $context->spentNanoseconds;
            $checked = null;
            if ($outcome === AnswerOutcome::Answered) {
                $read = function () use ($context, $search, &$spent): array {
                    $started = hrtime(true);
                    $outerTimeout = $this->timeout($context->connection, $this->remaining($spent), $context->nested);
                    $passages = self::passages($context, $search);
                    // Inside a caller's transaction the writer works under the caller's own limit.
                    $this->restoreTimeout($context->connection, $outerTimeout);
                    $spent += hrtime(true) - $started;

                    return $passages;
                };
                $passages = $context->nested ? $read() : $this->inTransaction($connection, $read);
                $this->remaining($spent);
                if ($passages === []) {
                    $outcome = AnswerOutcome::NothingFound;
                } else {
                    $checked = CheckedAnswer::write($writer, $request->question, $passages, $budget);
                    if ($checked->claims === []) {
                        $outcome = AnswerOutcome::NoClaims;
                    }
                }
            }

            $answer = new Answer($outcome, $checked->claims ?? [], $checked->dropped ?? [], $search, $checked?->writer, self::uuid());
            $record = AnswerRecord::fromAnswer($answer, $context, $request->threshold, $checked?->durationMicroseconds, $this->settings->storeAnswerText);
            $write = function () use ($connection, $context, $spent, $record): void {
                $outerTimeout = $this->timeout($connection, $this->remaining($spent), $context->nested);
                $this->recorder->record($record);
                $this->restoreTimeout($connection, $outerTimeout);
            };
            if ($context->nested) {
                $write();
            } else {
                $this->inTransaction($connection, $write);
            }

            return $answer;
        };

        try {
            return $context->nested ? $this->underSavepoint($context->connection, $work) : $work();
        } catch (QueryException|PDOException $e) {
            $sqlState = $e->getCode();
        }

        throw new SearchFailed($sqlState);
    }

    /** @return list<Passage> */
    private static function passages(#[\SensitiveParameter] SearchContext $context, #[\SensitiveParameter] SearchResult $search): array
    {
        $corpus = $context->corpus;
        $scope = $context->scope;
        $keys = $search->keys();
        $places = implode(', ', array_fill(0, count($keys), '?'));
        $sql = <<<SQL
            SELECT d.{$corpus->key} AS key, coalesce(d.{$corpus->text}, '') AS passage
            FROM {$corpus->table} AS d
            WHERE ({$scope->sql}) AND d.{$corpus->key} IN ({$places})
            SQL;

        $byKey = [];
        foreach ($context->connection->select($sql, [...$scope->bindings, ...$keys], false) as $row) {
            $values = Row::values($row);
            $key = $values['key'] ?? null;
            $text = $values['passage'] ?? null;
            if ((! is_int($key) && ! is_string($key)) || ! is_string($text) || isset($byKey[FusedSearch::slot($key)])) {
                throw new SearchFailed(null);
            }
            $byKey[FusedSearch::slot($key)] = new Passage($key, $text);
        }

        $passages = [];
        foreach ($keys as $key) {
            $slot = FusedSearch::slot($key);
            if (isset($byKey[$slot])) {
                $passages[] = $byKey[$slot];
            }
        }

        return $passages;
    }
}
