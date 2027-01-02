<?php

namespace App\Console\Commands;

use App\Ask\AnswerAgent;
use App\Ask\Ask;
use App\Ask\ModelFailure;
use App\Ask\ModelWriter;
use App\Imports\DedupKeys;
use App\Masking\MaskOutcome;
use App\Models\Comment;
use App\Models\Workspace;
use App\Search\AskCorpus;
use App\Search\AskSearch;
use App\Support\WorkspaceContext;
use Citable\Retrieval\Record\RecordSchema;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class EvaluationAnswerCommand extends Command
{
    use EvaluationInput;
    use EvaluationReport;
    use EvaluationScratch;

    protected $signature = 'evaluation:answer {--texts=} {--questions=} {--references=} {--output=} {--model=} {--scratch} {--demo}';

    protected $description = 'Measure Ask in an empty scratch database. Throw the database away afterwards.';

    public function handle(WorkspaceContext $context): int
    {
        $texts = $this->option('texts');
        $questions = $this->option('questions');
        $references = $this->option('references');
        $output = $this->option('output');
        $error = $this->scratchError($texts, $questions, $output, $references);
        if ($error !== null) {
            return $this->report($error, self::INVALID);
        }
        foreach (['.corpus', '.references'] as $suffix) {
            if (file_exists($output.$suffix) || is_link($output.$suffix)) {
                return $this->report('output_exists', self::INVALID);
            }
        }
        $model = $this->option('model');
        $revision = getenv('LLM_MODEL_REVISION');
        $hash = getenv('LLM_MODEL_SHA256');
        if (! is_string($model) || $model !== Config::get('ai.providers.openai-compatible.models.text.default')
            || ! preg_match('/\A[a-zA-Z0-9._-]+\z/', $model) || ! preg_match('/\A[0-9a-f]{40}\z/', (string) $revision)
            || ! preg_match('/\A[0-9a-f]{64}\z/', (string) $hash)) {
            return $this->report('invalid_model', self::INVALID);
        }
        $folder = dirname($output).'/.answers-'.bin2hex(random_bytes(12));
        if (! @mkdir($folder, 0700)) {
            return $this->report('output_failed', self::FAILURE);
        }

        $original = Config::getMany(['queue.default', 'imports.dedup_key']);
        $this->item = 'line 1';
        $this->failure = 'unsafe_database';
        $this->key = 'fa-eval-'.bin2hex(random_bytes(16));
        $this->sent = $this->count = 0;
        $this->model = null;
        $this->files = [];
        try {
            $start = hrtime(true);
            $date = now('UTC')->toIso8601ZuluString();
            [$workspace, $ids, $embed] = DB::transaction(function () use ($context, $texts) {
                $this->guardDatabase();
                Config::set(['queue.default' => 'sync', 'imports.dedup_key' => random_bytes(DedupKeys::MIN_KEY_BYTES)]);
                $workspace = Workspace::query()->create(['name' => 'Evaluation']);

                return [$workspace, ...$context->run($workspace->id, fn () => $this->loadCorpus($workspace, $texts))];
            });
            $corpus = $context->run($workspace->id, function () use ($ids): string {
                $bytes = '';
                foreach (Comment::query()->orderBy('id')->pluck('masked_text', 'id') as $id => $text) {
                    $bytes .= self::encodeLine(['id' => $ids[$id], 'text' => $text]);
                }

                return $bytes;
            });
            $masked = '';
            $count = 0;
            if (! is_file($references) || filesize($references) !== 0) {
                $this->masked($references, function (array $item, MaskOutcome $answer) use (&$masked, &$count): void {
                    $masked .= self::encodeLine(['id' => $item['id'], 'text' => $answer->maskedText]);
                    $count++;
                });
            }
            if ($this->option('demo') && $embed->name !== self::DEMO['embed']) {
                throw new RuntimeException;
            }
            $this->failure = 'input_failed';
            $source = is_file($questions) ? @fopen($questions, 'rb') : false;
            if ($source === false) {
                throw new RuntimeException;
            }
            try {
                $queries = iterator_to_array($this->batches($source, PHP_INT_MAX))[0];
            } finally {
                fclose($source);
            }
            $loading = (hrtime(true) - $start) / 1e9;
            $this->failure = 'answer_failed';
            $seconds = [];
            $rows = '';
            for ($round = 1; $round <= 3; $round++) {
                $start = hrtime(true);
                foreach ($queries as $query) {
                    $this->item = "round $round ".$query['id'];
                    $row = $context->run($workspace->id, fn () => $this->askQuestion($query['text'], $workspace->id, $ids));
                    $rows .= self::encodeLine(['id' => $query['id'], 'round' => $round] + $row);
                }
                $seconds[] = (hrtime(true) - $start) / 1e9;
            }
            foreach ($this->files as $task => $files) {
                if ($this->files($task) !== $files) {
                    throw new RuntimeException;
                }
            }
            $this->failure = 'output_failed';
            $mode = AskSearch::mode()->value;
            $record = [
                'stage' => 'answer', 'date' => $date, 'texts' => count($ids), 'items' => count($queries), 'references' => $count,
                'seconds' => ['load' => $loading, 'rounds' => $seconds],
                'models' => [
                    'mask' => ['name' => $this->model] + $this->files['mask'],
                    'embed' => ['name' => $embed->name] + $this->files['embed'],
                    'writer' => ['name' => $model, 'revision' => $revision, 'file_hash' => $hash],
                ],
                'settings' => [
                    'search' => $mode, 'threshold' => Config::float('ask.thresholds.'.$mode), 'limit' => AskSearch::KEPT,
                    'answer_timeout_ms' => Config::integer('retrieval.answer_timeout_ms'), 'prompt' => AnswerAgent::VERSION,
                ],
                'sha256' => [
                    'texts' => hash_file('sha256', $texts), 'questions' => hash_file('sha256', $questions),
                    'references' => hash_file('sha256', $references), 'corpus' => hash('sha256', $corpus),
                    'masked' => hash('sha256', $masked), 'answers' => hash('sha256', $rows),
                ],
            ];
            $this->publish($folder, $output, $rows, $record, ['.corpus' => $corpus, '.references' => $masked]);

            return $this->report('questions '.count($queries).' rounds '.count($seconds), self::SUCCESS);
        } catch (Throwable $error) {
            // An exception's message can hold the text, its kind cannot.
            $kind = $error instanceof ModelFailure ? $error->reason : class_basename($error);

            return $this->report("$this->failure $kind $this->item", self::FAILURE);
        } finally {
            Config::set($original);
            @unlink($folder.'/rows');
            @rmdir($folder);
        }
    }

    /** @param  array<string, mixed>  $row */
    private static function encodeLine(array $row): string
    {
        return json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
    }

    /**
     * @param  array<int, string>  $ids
     * @return array<string, mixed>
     */
    private function askQuestion(#[\SensitiveParameter] string $text, int $workspace, array $ids): array
    {
        // A refusal before writing must not see the previous question's claims.
        $writer = app(ModelWriter::class);
        $ask = app(Ask::class, ['writer' => $writer]);
        $start = hrtime(true);
        $failure = null;
        $written = $shown = [];
        try {
            $answer = $ask->answer($text);
            $milliseconds = intdiv(hrtime(true) - $start, 1_000_000);
            $score = $answer->check_results['deciding_score'];
            foreach ($writer->written->claims ?? [] as $claim) {
                $citations = [];
                foreach ($claim->citations as $citation) {
                    $citations[] = ['id' => $ids[$citation->key], 'quote' => $citation->quote];
                }
                $written[] = ['text' => $claim->text, 'citations' => $citations];
            }
            foreach ($answer->claimTexts() as $claim) {
                $shown[] = ['text' => $claim, 'citations' => []];
            }
            foreach ($answer->citations as $citation) {
                $shown[$citation['claim']]['citations'][] = ['id' => $ids[$citation['comment_id']], 'quote' => $citation['quote']];
            }
        } catch (ModelFailure $error) {
            if (! in_array($error->reason, [ModelFailure::SLOW, ModelFailure::REFUSED, ModelFailure::INVALID], true)) {
                throw $error;
            }
            $milliseconds = intdiv(hrtime(true) - $start, 1_000_000);
            $failure = $error->reason;
            // Ask commits the search before writing. Only this command uses the scratch workspace.
            $score = DB::table(RecordSchema::TABLE)->where('corpus', AskCorpus::NAME)
                ->where('scope_column', AskCorpus::SCOPE_COLUMN)->where('scope_value', (string) $workspace)
                ->latest('searched_at')->selectRaw("results->0->>'score' as score")->firstOrFail()->score;
            $score = (float) $score;
        }

        return [
            'outcome' => $answer->outcome->value ?? 'failed', 'score' => $score,
            'read' => array_map(fn ($key) => $ids[$key], $writer->readIds),
            'written' => $written, 'shown' => $shown, 'dropped' => $answer->check_results['dropped'] ?? [],
            'writer' => $answer->writer ?? null, 'ms' => $milliseconds, 'failure' => $failure,
        ];
    }
}
