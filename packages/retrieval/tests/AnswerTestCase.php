<?php

declare(strict_types=1);

namespace Citable\Retrieval\Tests;

use Citable\Retrieval\Answer\Answer;
use Citable\Retrieval\Answer\Answerer;
use Citable\Retrieval\Answer\AnswerRequest;
use Citable\Retrieval\Answer\Citation;
use Citable\Retrieval\Answer\Claim;
use Citable\Retrieval\Answer\Writer;
use Citable\Retrieval\Answer\WrittenAnswer;
use Citable\Retrieval\Mode;
use Citable\Retrieval\QueryVector;
use Citable\Retrieval\Scope;
use Citable\Retrieval\SearchRequest;
use Citable\Retrieval\Testing\AssertsAnswers;
use Citable\Retrieval\Testing\ScriptedWriter;
use Citable\Retrieval\Tests\Fixtures\VectorNotesCorpus;
use Closure;
use Illuminate\Support\Facades\DB;
use ReflectionFunction;
use SensitiveParameterValue;
use SplObjectStorage;
use Throwable;

abstract class AnswerTestCase extends VectorTestCase
{
    use AssertsAnswers;

    protected function bindWriter(?ScriptedWriter $writer = null): ScriptedWriter
    {
        self::assertNotNull($this->app);
        $writer ??= new ScriptedWriter(new WrittenAnswer('writer@1', [new Claim('A delivery', [new Citation(1, 'parcel')])]));
        $this->app->instance(Writer::class, $writer);

        return $writer;
    }

    protected function ask(
        Mode $mode = Mode::Keyword,
        ?float $threshold = null,
        ?int $budget = null,
        #[\SensitiveParameter] string $question = 'When was it sent?',
        ?Scope $scope = null,
        int $limit = 10,
    ): Answer {
        self::assertNotNull($this->app);
        $search = new SearchRequest(
            $mode === Mode::Vector ? '' : 'parcel',
            $scope ?? Scope::where('tenant_id', 1),
            $limit,
            $mode,
            match ($mode) {
                Mode::Keyword => self::KEYWORD,
                Mode::Vector => self::VECTOR,
                Mode::Fused, Mode::FusedRerank => self::FUSED,
            },
            $mode === Mode::Keyword ? null : new QueryVector([1, 0, 0], self::MODEL),
        );

        return $this->app->make(Answerer::class)->answer(new VectorNotesCorpus, new AnswerRequest($question, $search, $threshold, $budget));
    }

    /**
     * Walks the arguments of the package's own frames, into arrays, closures and its own values;
     * a trace printed as text would show an array or an object by its type only.
     *
     * @param  list<string>  $markers
     */
    protected static function assertTraceHoldsNone(Throwable $failure, array $markers): void
    {
        $frames = array_filter($failure->getTrace(), static fn (array $frame): bool => str_starts_with($frame['class'] ?? '', 'Citable\\Retrieval\\')
            && ! str_starts_with($frame['class'] ?? '', 'Citable\\Retrieval\\Tests\\'));
        $pending = array_values(array_map(static fn (array $frame): mixed => $frame['args'] ?? [], $frames));
        self::assertNotSame([], array_filter($pending), 'The trace holds no arguments, so this check proves nothing.');
        $seen = new SplObjectStorage;
        while ($pending !== []) {
            $value = array_pop($pending);
            self::assertNotInstanceOf(Throwable::class, $value);
            if (is_string($value)) {
                foreach ($markers as $marker) {
                    self::assertStringNotContainsString($marker, $value);
                }
            } elseif (is_array($value)) {
                array_push($pending, ...array_keys($value), ...array_values($value));
            } elseif (is_object($value) && ! $value instanceof SensitiveParameterValue && ! $seen->contains($value)) {
                $seen->attach($value);
                if ($value instanceof Closure) {
                    array_push($pending, ...array_values((new ReflectionFunction($value))->getClosureUsedVariables()));
                } elseif (str_starts_with($value::class, 'Citable\\Retrieval\\')) {
                    array_push($pending, ...array_values((array) $value));
                }
            }
        }
    }

    /** @return array<array-key, mixed> */
    protected function answerRecord(Answer $answer): array
    {
        $row = DB::table('retrieval_answers')->where('id', $answer->recordId)->first();
        self::assertNotNull($row);

        return get_object_vars($row);
    }
}
