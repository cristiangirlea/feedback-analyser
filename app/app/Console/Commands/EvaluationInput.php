<?php

namespace App\Console\Commands;

use App\Bridge\BridgeCalls;
use App\Embedding\BatchOutcome;
use App\Embedding\EmbeddingProcessor;
use App\Embedding\PendingTexts;
use App\Embedding\TextBatchClient;
use App\Imports\DedupKeys;
use App\Imports\MappedRow;
use App\Masking\Masker;
use App\Masking\MaskingClock;
use App\Masking\MaskingProcessor;
use App\Masking\MaskOutcome;
use App\Masking\MaskRow;
use App\Masking\MemorySubmissions;
use App\Masking\ModelProvenance;
use App\Models\Embedding;
use App\Models\RegisteredModel;
use App\Models\Segment;
use App\Models\Source;
use App\Models\Workspace;
use Closure;
use Generator;
use Illuminate\Support\Facades\Config;
use PhpAiBridge\Client;
use RuntimeException;

trait EvaluationInput
{
    private const array DEMO = ['mask' => 'rules-only-not-a-model', 'sentiment' => 'word-list-demo-not-a-model', 'embed' => 'hashing-bow-not-a-model'];

    private string $failure;

    /** @var array<string, array{revision: string, file_hash: string}> */
    private array $files = [];

    private string $stage;

    private string $item = 'line 1';

    private ?string $model = null;

    private string $key;

    private int $sent = 0;

    private int $count = 0;

    /**
     * @param  resource  $source
     * @return Generator<int, non-empty-list<array{id: string, text: string}>>
     */
    private function batches($source, int $limit): Generator
    {
        $seen = [];
        $items = [];
        $number = 0;
        while (($line = fgets($source)) !== false) {
            $this->item = 'line '.(++$number);
            $item = json_decode($line, true);
            // The decoder collapses repeated keys, so count the two keys and two string values too.
            if (preg_match_all('/"(?:[^"\\\\]++|\\\\.)*+"/s', $line) !== 4
                || ! is_array($item) || count($item) !== 2 || ! is_string($item['id'] ?? null)
                || ! is_string($item['text'] ?? null) || trim($item['id']) === ''
                || preg_match('/[\p{C}\p{Zl}\p{Zp}]/u', $item['id']) !== 0) {
                throw new RuntimeException('invalid_item');
            }
            if (isset($seen[$item['id']])) {
                throw new RuntimeException('duplicate_id');
            }
            $seen[$item['id']] = true;
            $this->item = $item['id'];
            if ($this->stage === 'sentiment') {
                if (mb_strlen($item['text'], 'UTF-8') > Config::integer('sentiment.text_chars')) {
                    throw new RuntimeException('text_too_long');
                }
                if (BridgeCalls::blank($item['text'])) {
                    throw new RuntimeException('blank_text');
                }
            }
            $items[] = ['id' => $item['id'], 'text' => $item['text']];
            if (count($items) === $limit) {
                yield $items;
                $items = [];
            }
        }
        if (! feof($source) || $number === 0) {
            $this->item = 'line '.($number + 1);
            throw new RuntimeException($number === 0 ? 'empty_input' : 'input_failed');
        }
        if ($items !== []) {
            yield $items;
        }
    }

    /**
     * @param  non-empty-list<array{id: string, text: string}>  $items
     * @param  Closure(array{id: string, text: string}, MaskOutcome): void  $consume
     */
    private function mask(Masker $masker, MaskingClock $clock, array $items, string $identity, Closure $consume): void
    {
        $rows = [];
        foreach ($items as $item) {
            $rows[] = new MaskRow($item['text'], [], $this->key.'-'.(++$this->sent), $identity, new MemorySubmissions);
        }
        $offset = $settled = 0;
        $settle = function (int $index, MaskOutcome $answer) use ($items, $rows, $clock, &$offset, &$settled, $consume): bool {
            $index += $offset;
            $this->item = $items[$index]['id'];
            for ($retry = 0; $answer->kind === MaskOutcome::FAULTED && $retry < Config::integer('masking.retries'); $retry++) {
                $row = $rows[$index];
                $row = $rows[$index] = new MaskRow($row->text, [], $this->key.'-'.(++$this->sent), $row->model, new MemorySubmissions);
                $answer = app(Masker::class)->mask($row->text, [], $row->key, $row->model, $row->submissions, $this->deadline($clock));
            }
            if ($answer->kind !== MaskOutcome::MASKED) {
                throw new RuntimeException($answer->reason === null ? ($answer->pauseReason ?? $answer->kind) : $answer->reason->value);
            }
            foreach ($rows[$index]->submissions->saved() as $saved) {
                if (isset($saved['model'])) {
                    $this->answered($saved['model']);
                }
            }
            $consume($items[$index], $answer);
            $settled++;
            $this->item = $items[$index + 1]['id'] ?? $this->item;

            return true;
        };

        // Keep the submissions for rows whose jobs are still in flight.
        do {
            $before = $settled;
            $stop = $masker->maskRows(array_slice($rows, $offset), PHP_FLOAT_MAX, $this->deadline($clock), $settle);
            $answered = $settled - $before;
            $offset += $answered;
        } while ($stop?->kind === MaskOutcome::LATER && $answered > 0);

        if ($stop !== null) {
            throw new RuntimeException($stop->pauseReason ?? $stop->kind);
        }
    }

    /** @param  list<string>  $texts */
    private function submit(TextBatchClient $classifier, Client $client, MaskingClock $clock, array $texts): BatchOutcome
    {
        $retries = Config::integer('masking.retries');
        $failures = [BatchOutcome::WRONG => 0, BatchOutcome::FAULTED => 0];
        while (true) {
            $answer = $classifier->submit($client, $texts, fn (): string => $this->key.'-'.(++$this->sent), $this->deadline($clock), false, $this->stage === 'embed' ? 'embedding' : 'sentiment');
            if (! isset($failures[$answer->kind]) || ++$failures[$answer->kind] > $retries) {
                return $answer;
            }
        }
    }

    private function deadline(MaskingClock $clock): float
    {
        return $clock->now() + Config::integer(match ($this->stage) {
            'mask' => 'masking', 'embed' => 'embedding', default => 'sentiment'
        }.'.job_timeout');
    }

    private function answered(string $name): void
    {
        if (($this->option('demo') && $name !== self::DEMO[$this->stage]) || ($this->model !== null && $this->model !== $name)) {
            throw new RuntimeException('model_changed');
        }
        $this->model = $name;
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

    /** @return array{array<int, string>, RegisteredModel} */
    private function loadCorpus(Workspace $workspace, string $texts): array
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

        return [$ids, $model];
    }
}
