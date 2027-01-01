<?php

namespace App\Console\Commands;

use App\Bridge\BridgeCalls;
use App\Embedding\Batch;
use App\Embedding\BatchOutcome;
use App\Embedding\PendingTexts;
use App\Embedding\TextBatchClient;
use App\Embedding\Windows;
use App\Masking\Masker;
use App\Masking\MaskingClock;
use App\Masking\MaskOutcome;
use App\Masking\ModelProvenance;
use App\Segmentation\Segmenter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use PhpAiBridge\Client;
use RuntimeException;
use Throwable;

final class EvaluationPredictCommand extends Command
{
    protected $signature = 'evaluation:predict {stage} {--input=} {--output=} {--min-score=} {--clauses=} {--demo}';

    protected $description = 'Predict on evaluation items without opening a workspace';

    use EvaluationInput;
    use EvaluationReport;

    /** @var resource */
    private $file;

    public function handle(Masker $masker, TextBatchClient $classifier, BridgeCalls $calls, MaskingClock $clock): int
    {
        $stage = $this->argument('stage');
        $input = $this->option('input');
        $output = $this->option('output');
        $score = $this->option('min-score');
        $clauses = $this->option('clauses');
        if (! in_array($stage, ['mask', 'sentiment', 'segment', 'embed'], true)
            || ($clauses !== null && ($stage !== 'segment' || ! in_array($clauses, ['on', 'off'], true))) || ! is_string($input) || ! is_string($output)
            || $input === '' || $output === '' || $output === '-' || str_contains($input, '://') || str_contains($output, '://')
            || ($score !== null && ($stage !== 'mask' || ! is_numeric($score) || (float) $score < 0 || (float) $score > 1))) {
            return $this->report('invalid_options', self::INVALID);
        }

        $this->stage = $stage;
        $this->model = null;
        $this->count = $this->sent = 0;
        $this->item = 'line 1';
        $original = Config::float('masking.min_score');
        $metadata = $output.'.json';
        if (file_exists($output) || is_link($output) || file_exists($metadata) || is_link($metadata)) {
            return $this->report('output_exists', self::INVALID);
        }

        $folder = dirname($output).'/.predict-'.bin2hex(random_bytes(12));
        if (! @mkdir($folder, 0700)) {
            return $this->report('output_failed', self::FAILURE);
        }

        $source = false;
        try {
            $source = $input === '-' ? STDIN : (is_file($input) ? @fopen($input, 'rb') : false);
            if ($source === false) {
                return $this->report('input_failed', self::INVALID);
            }
            $file = @fopen($folder.'/rows', 'xb');
            if ($file === false) {
                return $this->report('output_failed', self::FAILURE);
            }
            $this->file = $file;
            $this->key = 'fa-eval-'.bin2hex(random_bytes(16));
            if ($score !== null) {
                Config::set('masking.min_score', (float) $score);
            }

            $provenance = $this->provenance();
            $settings = match ($stage) {
                'mask' => Masker::settings(),
                'segment' => [
                    'clauses' => $clauses === null ? Config::boolean('segments.clauses') : $clauses === 'on',
                    'language' => Config::string('segments.default_language'),
                ],
                'embed' => [
                    'window_chars' => Config::integer('embedding.window_chars'),
                    'batch_texts' => Config::integer('embedding.batch_texts'),
                    'timeout' => Config::integer('embedding.task_timeout_ms'),
                ],
                default => [
                    'text_chars' => Config::integer('sentiment.text_chars'),
                    'batch_texts' => Config::integer('sentiment.batch_texts'),
                    'timeout' => Config::integer('sentiment.task_timeout_ms'),
                ],
            };
            $limit = match ($stage) {
                'mask', 'segment' => Config::integer('masking.batch_rows'),
                'embed' => min(Client::MAX_TEXTS, Config::integer('embedding.batch_texts')),
                default => min(Client::MAX_TEXTS, Config::integer('sentiment.batch_texts')),
            };
            $segmenter = $stage === 'segment' ? new Segmenter($settings['clauses'], $settings['language']) : null;
            $started = hrtime(true);
            foreach ($this->batches($source, max(1, $limit)) as $items) {
                $this->item = $items[0]['id'];
                if ($provenance === null) {
                    throw new RuntimeException('model_provenance_missing');
                }
                if ($stage === 'mask') {
                    $this->mask($masker, $clock, $items, $provenance['revision'].' '.$provenance['file_hash'], function (array $item, MaskOutcome $answer): void {
                        $spans = array_map(fn (array $span): array => array_intersect_key($span, array_flip(['start', 'end', 'label', 'score'])), $answer->spans);
                        $this->write(['id' => $this->item, 'masked_text' => $answer->maskedText, 'spans' => $spans]);
                    });
                } elseif ($segmenter !== null) {
                    foreach ($items as $item) {
                        $this->item = $item['id'];
                        $segments = array_map(fn ($segment) => ['start' => $segment->start, 'end' => $segment->end], $segmenter->segment($item['text']));
                        $this->write(['id' => $this->item, 'segments' => $segments]);
                    }
                } else {
                    $this->predictTexts($classifier, $calls, $clock, $items);
                }
                if ($this->provenance() !== $provenance) {
                    throw new RuntimeException('model_changed');
                }
            }

            $record = json_encode([
                'seconds' => (hrtime(true) - $started) / 1e9,
                'stage' => $stage, 'model' => $this->model, 'items' => $this->count,
                'settings' => $settings, 'request_timeout_ms' => BridgeCalls::requestTimeout(),
                'retries' => Config::integer('masking.retries'),
                'retry_base_ms' => Config::integer('masking.retry_base_ms'),
                'retry_max_ms' => Config::integer('masking.retry_max_ms'),
            ] + $provenance, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";

            if (! @fflush($file) || ! @fclose($file) || @file_put_contents($folder.'/record', $record) !== strlen($record)
                || ! @link($folder.'/record', $metadata)) {
                throw new RuntimeException('output_failed');
            }
            // A hard link publishes a complete file exclusively, even when two runs race.
            if (! @link($folder.'/rows', $output)) {
                @unlink($metadata);
                throw new RuntimeException('output_failed');
            }

            return $this->report(rtrim($record), self::SUCCESS);
        } catch (RuntimeException $error) {
            $code = $error->getMessage();
            if (preg_match('/\A[a-z][a-z0-9_]*\z/', $code) !== 1) {
                $code = 'prediction_failed';
            }

            return $this->report($code.' '.$this->item, self::FAILURE);
        } catch (Throwable) {
            return $this->report('prediction_failed '.$this->item, self::FAILURE);
        } finally {
            Config::set('masking.min_score', $original);
            if (is_resource($source) && $input !== '-') {
                fclose($source);
            }
            if (isset($file) && is_resource($file)) {
                fclose($file);
            }
            @unlink($folder.'/record');
            @unlink($folder.'/rows');
            @rmdir($folder);
        }
    }

    /** @return array{revision: string, file_hash: string}|null */
    private function provenance(): ?array
    {
        if ($this->stage === 'segment') {
            return ['revision' => INTL_ICU_VERSION, 'file_hash' => ''];
        }
        if ($this->option('demo')) {
            return ['revision' => 'demo', 'file_hash' => ''];
        }

        return match ($this->stage) {
            'mask' => ModelProvenance::redact(),
            'embed' => ModelProvenance::embed(),
            default => ModelProvenance::classify(),
        };
    }

    /** @param  non-empty-list<array{id: string, text: string}>  $items */
    private function predictTexts(TextBatchClient $classifier, BridgeCalls $calls, MaskingClock $clock, array $items): void
    {
        $client = $calls->client() ?? throw new RuntimeException('bridge_not_configured');
        $pending = [];
        $embed = $this->stage === 'embed';
        $chars = Config::integer('embedding.window_chars');
        $windows = new Windows($chars);
        $limit = min(Client::MAX_TEXTS, Config::integer($embed ? 'embedding.batch_texts' : 'sentiment.batch_texts'));
        foreach ($items as $index => $item) {
            $this->item = $item['id'];
            $texts = $embed ? $windows->of($item['text']) : [$item['text']];
            if ($texts === []) {
                throw new RuntimeException('blank_text');
            }
            // Window zero comes last, as in the embedding queue.
            foreach ([...array_slice(array_keys($texts), 1), 0] as $ordinal) {
                $pending[] = ['kind' => PendingTexts::COMMENT, 'id' => $index, 'ordinal' => $ordinal, 'windows' => count($texts), 'chars' => $embed ? $chars : null, 'text' => $texts[$ordinal]];
            }
        }
        while ($pending !== []) {
            $batch = Batch::fill(array_slice($pending, 0, $limit), Config::integer($embed ? 'embedding.task_timeout_ms' : 'sentiment.task_timeout_ms'), task: $embed ? 'embed' : 'classify');
            $this->item = $items[$batch[0]['id']]['id'];
            $answer = $this->submit($classifier, $client, $clock, array_column($batch, 'text'));
            if (in_array($answer->kind, [BatchOutcome::WRONG, BatchOutcome::FAULTED], true) && count($batch) > 1) {
                // A rejected batch gives no index, so ask separately before naming a failing item.
                foreach ($batch as $entry) {
                    $this->item = $items[$entry['id']]['id'];
                    $single = $this->submit($classifier, $client, $clock, [$entry['text']]);
                    $this->writeAnswers($single, [$entry], $items);
                }
            } else {
                $this->writeAnswers($answer, $batch, $items);
            }
            $pending = array_slice($pending, count($batch));
        }
    }

    /**
     * @param  list<array{id: int, ordinal: int}>  $batch
     * @param  list<array{id: string, text: string}>  $items
     */
    private function writeAnswers(BatchOutcome $answer, array $batch, array $items): void
    {
        if ($answer->kind !== BatchOutcome::ACCEPTED) {
            throw new RuntimeException($answer->pauseReason ?? ($answer->kind === BatchOutcome::WRONG ? 'bridge_invalid_answer' : $answer->kind));
        }
        $this->answered($answer->model);
        if ($this->stage === 'embed') {
            foreach ($answer->vectors as $index => $vector) {
                $this->item = $items[$batch[$index]['id']]['id'];
                // The app stores separate windows, with no combined vector.
                if ($batch[$index]['ordinal'] === 0) {
                    $this->write(['id' => $this->item, 'vector' => base64_encode(pack('g*', ...$vector))]);
                }
            }

            return;
        }
        if ($answer->classification === null) {
            throw new RuntimeException('bridge_invalid_answer');
        }
        foreach ($answer->classification->results as $index => $result) {
            $this->item = $items[$batch[$index]['id']]['id'];
            $this->write(['id' => $this->item, 'label' => $result['label']]);
        }
    }

    /** @param  array<string, mixed>  $row */
    private function write(array $row): void
    {
        $line = json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n";
        if (@fwrite($this->file, $line) !== strlen($line)) {
            throw new RuntimeException('output_failed');
        }
        $this->count++;
    }
}
