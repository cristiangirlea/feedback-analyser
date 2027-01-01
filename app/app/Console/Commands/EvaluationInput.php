<?php

namespace App\Console\Commands;

use App\Bridge\BridgeCalls;
use App\Embedding\BatchOutcome;
use App\Embedding\TextBatchClient;
use App\Masking\Masker;
use App\Masking\MaskingClock;
use App\Masking\MaskOutcome;
use App\Masking\MaskRow;
use App\Masking\MemorySubmissions;
use Closure;
use Generator;
use Illuminate\Support\Facades\Config;
use PhpAiBridge\Client;
use RuntimeException;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

trait EvaluationInput
{
    private const array DEMO = ['mask' => 'rules-only-not-a-model', 'sentiment' => 'word-list-demo-not-a-model', 'embed' => 'hashing-bow-not-a-model'];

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

    private function report(string $message, int $status): int
    {
        $output = $this->output->getOutput();
        ($output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output)->writeln($message, OutputInterface::OUTPUT_RAW);

        return $status;
    }
}
