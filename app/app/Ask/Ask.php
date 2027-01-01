<?php

namespace App\Ask;

use App\Bridge\BridgeCalls;
use App\Comments\CommentFilter;
use App\Embedding\BatchOutcome;
use App\Embedding\TextBatchClient;
use App\Embedding\Windows;
use App\Imports\Reading\Text;
use App\Masking\Masker;
use App\Masking\MaskingClock;
use App\Masking\MaskOutcome;
use App\Masking\MemorySubmissions;
use App\Masking\ModelProvenance;
use App\Models\Question;
use App\Models\RegisteredModel;
use App\Search\AskCorpus;
use App\Search\AskSearch;
use App\Search\CommentCorpus;
use App\Support\OpenTransactions;
use App\Support\WorkspaceContext;
use Citable\Retrieval\Answer\Answerer;
use Citable\Retrieval\Answer\AnswerRequest;
use Citable\Retrieval\Answer\Writer;
use Citable\Retrieval\Exceptions\AnswerFailed;
use Citable\Retrieval\Exceptions\InvalidQuery;
use Citable\Retrieval\Exceptions\InvalidScope;
use Citable\Retrieval\Exceptions\InvalidVector;
use Citable\Retrieval\Exceptions\SearchFailed;
use Citable\Retrieval\Operator;
use Citable\Retrieval\QueryVector;
use Citable\Retrieval\Ranking\RankingRegistry;
use Citable\Retrieval\Retriever;
use Citable\Retrieval\Scope;
use Citable\Retrieval\Settings;
use Closure;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use PDOException;

final readonly class Ask
{
    public const int TOO_BROAD = 1;

    public function __construct(
        private AskSearch $search,
        private Retriever $retriever,
        private Settings $settings,
        private RankingRegistry $rankings,
        private MaskingClock $clock,
        private Writer $writer,
    ) {}

    /** @param (Closure(): int)|null $lockForWrite Locks and checks the caller, returning their user id. */
    public function answer(#[\SensitiveParameter] string $question, #[\SensitiveParameter] ?CommentFilter $filter = null, ?Closure $lockForWrite = null): Question
    {
        if (array_filter(OpenTransactions::depths()) !== []) {
            throw new LogicException('Ask cannot run inside a transaction.');
        }

        $workspace = app(WorkspaceContext::class)->id() ?? throw new InvalidScope('Ask needs a workspace.');
        $filter ??= CommentFilter::fromValues([]);
        try {
            [$model, $scope, $filters] = DB::transaction(function () use ($workspace, $filter): array {
                DB::select("select set_config('statement_timeout', ?, true)", [$this->settings->timeoutMilliseconds.'ms'], false);

                return [AskSearch::model($workspace), ...self::scope($filter, $workspace)];
            });
        } catch (PDOException $failure) {
            throw new SearchFailed($failure->getCode());
        }
        $masked = $this->mask($question);
        $vector = $this->embed($masked, $model);
        $fusion = AskCorpus::fusion($model, $this->rankings);
        $search = $this->search->request($masked, $scope, $vector, $fusion->name);
        $request = new AnswerRequest($masked, $search, Config::float('ask.thresholds.'.$search->mode->value));

        $writer = $this->writer;
        $recorder = new QuestionRecorder($masked, $filters, $writer, $lockForWrite);
        $answerer = new Answerer($this->retriever, $recorder, $this->settings, $writer);
        try {
            $answerer->answer(new AskCorpus($model), $request);
        } catch (AnswerFailed $failure) {
            $reason = $writer instanceof ModelWriter ? $writer->failure : null;
            throw new ModelFailure($failure->timedOut() ? ModelFailure::SLOW : ($reason ?? ModelFailure::INVALID));
        }

        return Question::query()->findOrFail($recorder->id);
    }

    /** @return array{Scope, array<string, mixed>} */
    private static function scope(#[\SensitiveParameter] CommentFilter $filter, int $workspace): array
    {
        if ($filter->words !== null || $filter->question !== null) {
            throw new InvalidScope('Ask uses the question as its search words.');
        }
        $filters = $filter->applied();
        $restricted = $filter->labels !== [] || $filter->theme !== null;
        if (! $restricted && $filter->language === null) {
            return [$filter->scope($workspace), $filters];
        }

        $matches = $filter->comments()->orderBy('id')->limit($restricted ? Scope::MAX_IN_VALUES + 1 : 1)->pluck('id');
        if ($matches->isEmpty()) {
            // Only a match proves that the typed language, label names and values are already stored.
            if ($filter->language !== null) {
                $filters['unmatched_language'] = true;
            }
            $filters['language'] = null;
            if ($filter->labels !== []) {
                $filters['label'] = null;
            }

            // The package records its scope, so a search that can find nothing names no typed filter.
            return [Scope::where(CommentCorpus::SCOPE_COLUMN, $workspace)->filter('id', Operator::LessThan, 1), $filters];
        }
        if (! $restricted) {
            return [$filter->scope($workspace), $filters];
        }
        if ($matches->count() > Scope::MAX_IN_VALUES) {
            throw new InvalidScope('Narrow the theme or label filter.', self::TOO_BROAD);
        }

        return [$filter->scope($workspace, $matches->all()), $filters];
    }

    private function mask(#[\SensitiveParameter] string $question): string
    {
        if (! Text::isValid($question) || BridgeCalls::blank($question)) {
            throw new InvalidQuery('Ask needs a readable question.');
        }

        $deadline = $this->clock->now() + Config::integer('masking.job_timeout');
        $result = app(Masker::class)->mask($question, [], 'fa-ask-'.Str::random(24), 'question', new MemorySubmissions, $deadline);
        if ($result->kind !== MaskOutcome::MASKED && $result->kind !== MaskOutcome::QUARANTINED) {
            throw new MaskingFailed('The masking service is unavailable.');
        }
        if ($result->kind === MaskOutcome::QUARANTINED || BridgeCalls::blank($result->maskedText)) {
            throw new InvalidQuery('The question could not be masked.');
        }

        return $result->maskedText;
    }

    private function embed(#[\SensitiveParameter] string $masked, RegisteredModel $model): QueryVector
    {
        // Only a process with the model volume can also check the revision and file hashes.
        $files = ModelProvenance::embed();
        if (Config::string('embedding.model_manifest_dir') !== ''
            && ($files === null || $files['revision'] !== $model->revision || $files['file_hash'] !== $model->file_hash)) {
            throw new InvalidVector('The embedding files do not match the current model.');
        }
        $client = app(BridgeCalls::class)->client() ?? throw new InvalidVector('The embedding service is unavailable.');
        $window = (new Windows(Config::integer('embedding.window_chars')))->of($masked)[0];
        $result = app(TextBatchClient::class)->submit(
            $client, [$window], fn (): string => 'fa-ask-'.Str::random(24),
            $this->clock->now() + Config::integer('embedding.job_timeout'), false, 'embedding',
        );
        if ($result->kind !== BatchOutcome::ACCEPTED || $result->model !== $model->name || ModelProvenance::embed() !== $files) {
            throw new InvalidVector('The current model could not embed the question.');
        }

        return new QueryVector($result->vectors[0], AskCorpus::model($model));
    }
}
