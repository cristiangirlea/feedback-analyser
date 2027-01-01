<?php

namespace App\Console\Commands;

use App\Bridge\BridgeCalls;
use App\Embedding\BatchOutcome;
use App\Embedding\EmbeddingProcessor;
use App\Embedding\PendingTexts;
use App\Embedding\TextBatchClient;
use App\Embedding\Windows;
use App\Imports\DedupKeys;
use App\Imports\MappedRow;
use App\Masking\Masker;
use App\Masking\MaskingClock;
use App\Masking\MaskingProcessor;
use App\Masking\MaskOutcome;
use App\Masking\ModelProvenance;
use App\Models\Embedding;
use App\Models\RegisteredModel;
use App\Models\Segment;
use App\Models\Source;
use App\Models\Workspace;
use App\Search\AskCorpus;
use App\Search\AskSearch;
use App\Support\WorkspaceContext;
use Citable\Retrieval\Mode;
use Citable\Retrieval\QueryVector;
use Citable\Retrieval\Ranking\RankingRegistry;
use Citable\Retrieval\Retriever;
use Citable\Retrieval\Scope;
use Citable\Retrieval\SearchRequest;
use Citable\Retrieval\SearchResult;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class EvaluationSearchCommand extends Command
{
    use EvaluationInput;

    protected $signature = 'evaluation:search {--texts=} {--questions=} {--output=} {--scratch} {--first-window} {--demo}';

    protected $description = 'Compare Ask searches in an empty scratch database';

    private string $failure;

    /** @var array<string, array{revision: string, file_hash: string}> */
    private array $files = [];

    public function handle(WorkspaceContext $context): int
    {
        $texts = $this->option('texts');
        $questions = $this->option('questions');
        $output = $this->option('output');
        foreach ([$texts, $questions, $output] as $path) {
            if (! is_string($path) || $path === '' || $path === '-' || str_contains($path, '://')) {
                return $this->report('invalid_options', self::INVALID);
            }
        }
        if (app()->isProduction() && ! $this->option('scratch')) {
            return $this->report('scratch_required', self::INVALID);
        }
        $metadata = $output.'.json';
        if (file_exists($output) || is_link($output) || file_exists($metadata) || is_link($metadata)) {
            return $this->report('output_exists', self::INVALID);
        }

        $original = Config::getMany(['ask.rerank', 'queue.default', 'imports.dedup_key']);
        $this->item = 'line 1';
        $this->failure = 'unsafe_database';
        $this->key = 'fa-eval-'.bin2hex(random_bytes(16));
        $this->sent = $this->count = 0;
        $this->model = null;
        $this->files = [];
        $folder = dirname($output).'/.search-'.bin2hex(random_bytes(12));
        if (! @mkdir($folder, 0700)) {
            return $this->report('output_failed', self::FAILURE);
        }

        try {
            $started = hrtime(true);
            DB::beginTransaction();
            try {
                $this->guardDatabase();
                Config::set(['queue.default' => 'sync', 'imports.dedup_key' => random_bytes(DedupKeys::MIN_KEY_BYTES)]);
                $workspace = Workspace::query()->create(['name' => 'Evaluation']);
                [$rows, $record] = $context->run($workspace->id, fn () => $this->compare($workspace, $texts, $questions));
            } finally {
                // Even a successful run leaves an empty database for the next repeat.
                DB::rollBack();
            }
            $this->failure = 'output_failed';
            $record['seconds'] = (hrtime(true) - $started) / 1e9;
            $json = json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
            if (@file_put_contents($folder.'/rows', $rows) !== strlen($rows)
                || @file_put_contents($folder.'/record', $json) !== strlen($json)
                || ! @link($folder.'/record', $metadata)) {
                throw new RuntimeException;
            }
            if (! @link($folder.'/rows', $output)) {
                @unlink($metadata);
                throw new RuntimeException;
            }

            return $this->report(rtrim($json), self::SUCCESS);
        } catch (Throwable) {
            return $this->report($this->failure.' '.$this->item, self::FAILURE);
        } finally {
            Config::set($original);
            @unlink($folder.'/record');
            @unlink($folder.'/rows');
            @rmdir($folder);
        }
    }

    private function guardDatabase(): void
    {
        if (! DB::scalar(<<<'SQL'
            select right(current_database(), 5) = '_test' and current_user = ?
                and not (rolsuper or rolbypassrls or pg_has_role((select relowner from pg_class where oid = 'workspaces'::regclass), 'USAGE'))
            from pg_roles where rolname = current_user
            SQL, [Config::string('database.connections.pgsql.username')])) {
            throw new RuntimeException;
        }
        DB::statement('lock table workspaces in share row exclusive mode nowait');
        // Every comment has a workspace by foreign key. A scoped count can hide them both.
        if (DB::scalar('select exists (select from app_workspace_ids())')) {
            throw new RuntimeException;
        }
    }

    /** @param  Closure(array{id: string, text: string}, MaskOutcome): void  $consume */
    private function masked(string $path, Closure $consume): void
    {
        $this->stage = 'mask';
        $this->failure = 'input_failed';
        $source = is_file($path) ? @fopen($path, 'rb') : false;
        if ($source === false) {
            throw new RuntimeException;
        }
        try {
            $masker = app(Masker::class);
            $clock = app(MaskingClock::class);
            foreach ($this->batches($source, Config::integer('masking.batch_rows')) as $items) {
                $this->item = $items[0]['id'];
                $this->failure = 'mask_failed';
                $files = $this->files['mask'] ??= $this->files('mask');
                $this->mask($masker, $clock, $items, $files['revision'].' '.$files['file_hash'], $consume);
                if ($this->files('mask') !== $files) {
                    throw new RuntimeException;
                }
                $this->failure = 'input_failed';
            }
        } finally {
            fclose($source);
        }
    }

    /** @return array{revision: string, file_hash: string} */
    private function files(string $task): array
    {
        return match ($task) {
            'mask' => ModelProvenance::redact(),
            'embed' => ModelProvenance::embed(),
            'rerank' => ModelProvenance::rerank(),
            default => throw new RuntimeException,
        } ?? throw new RuntimeException;
    }

    /**
     * @param  array<int, string>  $ids
     */
    private function embed(Workspace $workspace, array $ids): RegisteredModel
    {
        $this->failure = 'embed_failed';
        $processor = app(EmbeddingProcessor::class);
        $clock = app(MaskingClock::class);
        do {
            $start = $clock->now();
            [$status, , , $stored] = $processor->run($workspace->id, $start + Config::integer('embedding.job_seconds'), $start + Config::integer('embedding.job_timeout'));
        } while ($status === EmbeddingProcessor::MORE && $stored > 0);

        $modelId = $workspace->refresh()->embedding_model_id;
        $pending = app(PendingTexts::class)->next($modelId, 1)[0] ?? null;
        if ($pending !== null) {
            $this->item = $ids[$pending['id']];
            throw new RuntimeException;
        }
        if ($status !== EmbeddingProcessor::DONE || $modelId === null
            || Embedding::query()->ofCurrentModel()->whereNotNull('comment_id')->where('window_ordinal', 0)->count() !== count($ids)) {
            throw new RuntimeException;
        }

        return RegisteredModel::query()->findOrFail($modelId);
    }

    /** @return array{string, array<string, mixed>} */
    private function compare(Workspace $workspace, string $texts, string $questions): array
    {
        $source = Source::query()->create(['name' => 'Evaluation']);
        $keys = new DedupKeys($workspace->id, $source->id);
        $writer = app(MaskingProcessor::class);
        $ids = [];
        $this->masked($texts, function (array $item, MaskOutcome $answer) use ($source, $keys, $writer, &$ids): void {
            if (BridgeCalls::blank($answer->maskedText)) {
                throw new RuntimeException;
            }
            $mapped = new MappedRow(++$this->count, null, $item['text']);
            $comment = $writer->storeComment($source->id, $keys->for($mapped), $mapped, $answer, $this->files['mask']);
            $ids[$comment->id] = $item['id'];
        });
        // Ask reads no segment, and there are many times more of them than comments.
        Segment::query()->delete();
        $this->failure = 'embed_failed';
        $this->files['embed'] = $this->files('embed');
        $model = $this->embed($workspace, $ids);
        if ($model->revision !== $this->files['embed']['revision'] || $model->file_hash !== $this->files['embed']['file_hash']) {
            throw new RuntimeException;
        }
        $queries = [];
        $this->masked($questions, function (array $item, MaskOutcome $answer) use (&$queries): void {
            $queries[] = [$item['id'], $answer->maskedText];
        });
        $mask = $this->model;
        $this->stage = 'embed';
        $this->model = $model->name;
        $this->failure = 'embed_failed';
        $this->answered($model->name);
        $clock = app(MaskingClock::class);
        $client = app(BridgeCalls::class)->client() ?? throw new RuntimeException;
        $embedder = app(TextBatchClient::class);
        $windows = new Windows(Config::integer('embedding.window_chars'));
        $vectors = [];
        foreach ($queries as [$id, $query]) {
            $this->item = $id;
            $text = $windows->of($query)[0] ?? throw new RuntimeException;
            $answer = $this->submit($embedder, $client, $clock, [$text]);
            if ($answer->kind !== BatchOutcome::ACCEPTED) {
                throw new RuntimeException;
            }
            $this->answered($answer->model);
            $vectors[] = new QueryVector($answer->vectors[0], AskCorpus::model($model));
        }

        $this->failure = 'search_failed';
        $this->files['rerank'] = $this->files('rerank');
        $scope = Scope::where(AskCorpus::SCOPE_COLUMN, $workspace->id);
        $corpus = new AskCorpus($model);
        $fusion = AskCorpus::fusion($model, app(RankingRegistry::class));
        $retriever = app(Retriever::class);
        $ask = app(AskSearch::class);
        $reranker = null;
        $rows = '';
        $slowest = [];
        $timed = function (string $system, Closure $search) use (&$slowest): SearchResult {
            $start = hrtime(true);
            $result = $search();
            $slowest[$system] = max($slowest[$system] ?? 0, intdiv(hrtime(true) - $start, 1_000_000));

            return $result;
        };
        foreach ($this->option('first-window') ? [false, true] : [false] as $first) {
            if ($first) {
                Embedding::query()->ofCurrentModel()->where('window_ordinal', '>', 0)->delete();
            }
            foreach ($queries as $index => [$id, $query]) {
                $this->item = $id;
                $vector = $vectors[$index];
                $results = [];
                $suffix = $first ? '-first' : '';
                if (! $first) {
                    $results['keyword'] = $timed('keyword', fn () => $retriever->search($corpus, new SearchRequest($query, $scope, AskSearch::KEPT)));
                }
                $results['vector'] = $timed('vector'.$suffix, fn () => $retriever->search($corpus, new SearchRequest('', $scope, AskSearch::KEPT, Mode::Vector, $fusion->vectorVersion, $vector)));
                Config::set('ask.rerank', false);
                $results['fused'] = $timed('fused'.$suffix, fn () => $ask->search($query, $scope, $vector));
                if (! $first) {
                    Config::set('ask.rerank', true);
                    $result = $results['fused-rerank'] = $timed('fused-rerank', fn () => $ask->search($query, $scope, $vector));
                    $reranker ??= $result->reranker;
                    if ($result->reranker !== null && ($result->reranker !== $reranker
                        || ($this->option('demo') && $reranker !== 'lexical-demo-not-a-model'))) {
                        throw new RuntimeException;
                    }
                }
                foreach ($results as $name => $result) {
                    $score = $name === 'fused' ? $results['vector'] : $result;
                    $rows .= json_encode([
                        'id' => $id, 'system' => $name.$suffix,
                        'ranked' => array_map(fn ($key) => $ids[$key], $result->keys()),
                        'score' => $result->isEmpty() ? null : ($score->hits[0]->score ?? null),
                    ], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)."\n";
                }
            }
        }

        $this->failure = 'model_changed';
        foreach ($this->files as $task => $files) {
            if ($this->files($task) !== $files) {
                throw new RuntimeException;
            }
        }

        return [$rows, [
            'stage' => 'search', 'texts' => count($ids), 'items' => count($queries), 'slowest_ms' => $slowest,
            'models' => [
                'mask' => ['name' => $mask] + $this->files['mask'],
                'embed' => ['name' => $model->name, 'revision' => $model->revision, 'file_hash' => $model->file_hash],
                'rerank' => ['name' => $reranker] + $this->files['rerank'],
            ],
            'settings' => [
                'mask' => Masker::settings(), 'window_chars' => Config::integer('embedding.window_chars'),
                'batch_texts' => Config::integer('embedding.batch_texts'), 'first_window' => $this->option('first-window'),
                'limit' => AskSearch::KEPT, 'keyword' => $fusion->keywordVersion, 'fusion' => $fusion->name,
                'vector' => $fusion->vectorVersion, 'timeout_ms' => Config::integer('retrieval.timeout_ms'),
                'rerank_timeout_ms' => Config::integer('retrieval.rerank_timeout_ms'),
                'request_timeout_ms' => BridgeCalls::requestTimeout(), 'retries' => Config::integer('masking.retries'),
                'embed_timeout_ms' => Config::integer('embedding.task_timeout_ms'),
                'retry_base_ms' => Config::integer('masking.retry_base_ms'), 'retry_max_ms' => Config::integer('masking.retry_max_ms'),
            ],
        ]];
    }
}
