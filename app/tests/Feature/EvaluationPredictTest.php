<?php

use App\Masking\MaskingClock;
use App\Masking\ModelProvenance;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PhpAiBridge\Client;
use Symfony\Component\Process\Process;
use Tests\Support\FakeClock;
use Tests\Support\StubBridge;

beforeEach(function () {
    $this->bridge = stubBridge($transport);
    $this->transport = $transport;
    config(['sentiment.model_manifest_dir' => sentimentManifest(), 'masking.retries' => 1]);
    $this->folder = sys_get_temp_dir().'/predict-'.bin2hex(random_bytes(6));
    mkdir($this->folder);
    $this->output = $this->folder.'/out';
    $this->predict = function (string $stage, string $lines, array $options = []): int {
        file_put_contents($this->folder.'/input', $lines);

        return Artisan::call('evaluation:predict', $options + ['stage' => $stage, '--input' => $this->folder.'/input', '--output' => $this->output]);
    };
    $this->rows = fn () => array_map(fn ($line) => json_decode($line, true), file($this->output));
});

afterEach(function () {
    foreach (glob($this->folder.'/*') as $path) {
        unlink($path);
    }
    rmdir($this->folder);
});

it('predicts masking with original offsets and a local score override', function () {
    $this->bridge->script(['draining', 'ok']);
    $original = config('masking.min_score');
    $lines = '{"id":"a","text":"🙂 Ada Lovelace"}'."\n".'{"id":"b","text":"Hello"}';
    expect(($this->predict)('mask', $lines, ['--min-score' => '0.5']))->toBe(0);
    $rows = ($this->rows)();
    $record = json_decode(file_get_contents($this->output.'.json'), true);
    expect($rows)->toHaveCount(2)
        ->and($rows[0]['masked_text'])->toBe('🙂 [PER]')
        ->and($rows[0]['spans'][0])->toMatchArray(['start' => 2, 'end' => 14, 'label' => 'PER'])
        ->and(array_keys($rows[0]['spans'][0]))->toHaveCount(4)
        ->and($rows[1]['spans'])->toBe([])
        ->and($record)->toMatchArray(ModelProvenance::redact() + ['items' => 2, 'model' => StubBridge::MODEL])
        ->and($record['settings']['min_score'])->toBe(0.5)
        ->and(config('masking.min_score'))->toBe($original)
        ->and($this->transport->bodies)->toHaveCount(2)
        ->and(json_decode($this->transport->bodies[1], true)['input']['min_score'])->toBe(0.5);
});

it('predicts sentiment in order without queries or text in logs', function () {
    $this->bridge->classifyScript(['draining', 'ok']);
    $this->queries = $this->logs = [];
    DB::listen(function ($query) {
        $this->queries[] = $query->sql;
    });
    Event::listen(MessageLogged::class, function ($log) {
        $this->logs[] = $log->message;
    });
    $lines = '{"id":"a","text":"Good private marker"}'."\n".'{"id":"b","text":"Bad"}';
    expect(($this->predict)('sentiment', $lines))->toBe(0)
        ->and(($this->rows)())->toBe([['id' => 'a', 'label' => 'positive'], ['id' => 'b', 'label' => 'negative']])
        ->and($this->transport->bodies)->toHaveCount(2)
        ->and(json_decode($this->transport->bodies[1], true)['input']['texts'])->toBe(['Good private marker', 'Bad'])
        ->and(json_decode(Artisan::output(), true))->toMatchArray(ModelProvenance::classify() + ['items' => 2, 'model' => StubBridge::CLASSIFY_MODEL])
        ->and($this->queries)->toBe([])
        ->and($this->logs)->toBe([])
        ->and(Artisan::output())->not->toContain('private marker');
});

it('refuses invalid lines without publishing a prefix', function () {
    config(['masking.batch_rows' => 1]);
    $first = '{"id":"a","text":"private marker"}'."\n";
    foreach (['', $first.$first, $first.'{}', $first.'{"id":"a","id":"b","text":"x"}', $first.'{"id":"b","text":"x","text":"y"}', $first.'{"id":"b","id":"a","text":"y"}', $first.'{"id":"b","text":"x","other":1}', $first.'{"id":"b","text":0}', $first.'{', $first."\n", $first."{\"id\":\"b\",\"text\":\"\xff\"}"] as $lines) {
        expect(($this->predict)('mask', $lines))->toBe(1)
            ->and(Artisan::output())->toContain($lines === '' ? 'line 1' : 'line 2')->not->toContain('private marker')
            ->and(file_exists($this->output))->toBeFalse()
            ->and(file_exists($this->output.'.json'))->toBeFalse();
    }
});

it('refuses bad options and existing outputs', function () {
    foreach ([['stage' => 'other'], ['--min-score' => '1.1'], ['--min-score' => 'nan'], ['stage' => 'sentiment', '--min-score' => '0.5']] as $options) {
        expect(($this->predict)('mask', '', $options))->toBe(2);
    }
    foreach ([$this->output, $this->output.'.json'] as $path) {
        file_put_contents($path, 'existing');
        expect(($this->predict)('mask', ''))->toBe(2)->and(file_get_contents($path))->toBe('existing');
        unlink($path);
    }
});

it('refuses a sentiment item outside the stage limits', function () {
    config(['sentiment.text_chars' => 2]);
    foreach (['🙂🙂🙂' => 'text_too_long', "\u{a0}" => 'blank_text'] as $text => $code) {
        expect(($this->predict)('sentiment', json_encode(['id' => 'b', 'text' => $text])))->toBe(1)
            ->and(Artisan::output())->toContain($code.' b')
            ->and($this->transport->bodies)->toBe([]);
    }
});

it('stops at a failed prediction without leaking text', function () {
    config(['sentiment.batch_texts' => 1, 'masking.batch_rows' => 1]);
    $lines = '{"id":"a","text":"Good"}'."\n".'{"id":"b","text":"private marker"}';
    $this->bridge->script(['ok', 'bad_span']);
    $this->bridge->classifyScript(['ok', 'bad_label', 'bad_label']);
    foreach (['mask' => 'mask_invalid_answer', 'sentiment' => 'bridge_invalid_answer'] as $stage => $code) {
        expect(($this->predict)($stage, $lines))->toBe(1)
            ->and(Artisan::output())->toContain($code.' b')->not->toContain('private marker')
            ->and(file_exists($this->output))->toBeFalse()
            ->and(file_exists($this->output.'.json'))->toBeFalse();
    }
});

it('requires manifests and checks the demo identity', function () {
    config(['masking.model_manifest_dir' => '']);
    $line = '{"id":"a","text":"Good"}';
    expect(($this->predict)('mask', $line))->toBe(1)
        ->and(Artisan::output())->toContain('model_provenance_missing a')
        ->and(($this->predict)('mask', $line, ['--demo' => true]))->toBe(1)
        ->and(Artisan::output())->toContain('model_changed a')
        ->and(file_exists($this->output))->toBeFalse();
});

it('isolates a wrong sentiment answer in a batch', function () {
    $this->bridge->classifyScript(['bad_label', 'bad_label', 'ok', 'bad_label', 'bad_label']);
    $lines = '{"id":"a","text":"Good"}'."\n".'{"id":"b","text":"private marker"}';
    expect(($this->predict)('sentiment', $lines))->toBe(1)
        ->and(Artisan::output())->toContain('bridge_invalid_answer b')->not->toContain('private marker')
        ->and($this->transport->bodies)->toHaveCount(5)
        ->and(file_exists($this->output))->toBeFalse()
        ->and(file_exists($this->output.'.json'))->toBeFalse();
});

it('retries worker faults with new keys', function () {
    $this->bridge->script(['crashed', 'ok', 'crashed', 'crashed']);
    $this->bridge->classifyScript(['crashed', 'bad_label', 'ok']);
    $line = '{"id":"a","text":"Good"}';
    foreach (['mask', 'sentiment'] as $stage) {
        expect(($this->predict)($stage, $line))->toBe(0);
        unlink($this->output);
        unlink($this->output.'.json');
    }
    $keys = array_map(fn ($body) => json_decode($body, true)['idempotency_key'], $this->transport->bodies);
    expect(array_unique($keys))->toHaveCount(5)
        ->and(($this->predict)('mask', $line))->toBe(1)
        ->and(Artisan::output())->toContain('mask_failed a')
        ->and(file_exists($this->output))->toBeFalse();
});

it('continues masking the unanswered rows after a deadline', function () {
    config(['masking.texts_per_job' => 1, 'masking.job_timeout' => 20]);
    $clock = new FakeClock;
    app()->instance(MaskingClock::class, $clock);
    $this->transport->afterEachSubmission(fn (int $n) => $clock->advance($n === 1 ? 18 : 0));
    $lines = '{"id":"a","text":"Hello"}'."\n".'{"id":"b","text":"Bye"}';
    expect(($this->predict)('mask', $lines))->toBe(0)
        ->and(array_column(($this->rows)(), 'id'))->toBe(['a', 'b'])
        ->and($this->transport->bodies)->toHaveCount(2);
});

it('stops masking when a round answers nothing', function () {
    config(['masking.job_timeout' => 1]);
    app()->instance(MaskingClock::class, new class extends MaskingClock
    {
        private int $reads = 0;

        public function now(): float
        {
            if (++$this->reads > 10) {
                throw new LogicException('Too many rounds');
            }

            return 0.0;
        }
    });
    expect(($this->predict)('mask', '{"id":"a","text":"Hello"}'))->toBe(1)
        ->and(Artisan::output())->toContain('later a')
        ->and($this->transport->bodies)->toBe([])
        ->and(file_exists($this->output))->toBeFalse();
});

it('isolates a crashing sentiment text after batch retries', function () {
    $this->bridge->classifyScript(['crashed', 'crashed', 'ok', 'crashed', 'crashed']);
    $lines = '{"id":"a","text":"Good"}'."\n".'{"id":"b","text":"private marker"}';
    expect(($this->predict)('sentiment', $lines))->toBe(1)
        ->and(Artisan::output())->toContain('faulted b')->not->toContain('private marker')
        ->and(file_exists($this->output))->toBeFalse()
        ->and(file_exists($this->output.'.json'))->toBeFalse();
    $texts = array_map(fn ($body) => json_decode($body, true)['input']['texts'], $this->transport->bodies);
    expect($texts)->toBe([['Good', 'private marker'], ['Good', 'private marker'], ['Good'], ['private marker'], ['private marker']]);
});

it('pauses after the bridge stays busy through the retries', function () {
    config(['masking.retry_max_ms' => 1000]);
    app()->instance(MaskingClock::class, new FakeClock);
    $this->bridge->classifyScript(['busy', 'busy']);
    expect(($this->predict)('sentiment', '{"id":"a","text":"private marker"}'))->toBe(1)
        ->and(Artisan::output())->toContain('bridge_busy a')->not->toContain('private marker')
        ->and($this->transport->bodies)->toHaveCount(2)
        ->and(file_exists($this->output))->toBeFalse()
        ->and(file_exists($this->output.'.json'))->toBeFalse();
});

it('caps sentiment batches and keeps ids in input order', function () {
    config(['sentiment.batch_texts' => Client::MAX_TEXTS + 1]);
    $ids = array_map(fn (int $n) => 'row-'.$n, range(Client::MAX_TEXTS, 0));
    $lines = implode("\n", array_map(fn (string $id) => json_encode(['id' => $id, 'text' => 'Good']), $ids));
    expect(($this->predict)('sentiment', $lines))->toBe(0)
        ->and(array_column(($this->rows)(), 'id'))->toBe($ids);
    $sizes = array_map(fn ($body) => count(json_decode($body, true)['input']['texts']), $this->transport->bodies);
    expect($sizes)->toBe([Client::MAX_TEXTS, 1]);
});

it('reads standard input across batches', function () {
    $script = <<<'PHP'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
        $kernel->bootstrap();
        $bridge = new Tests\Support\StubBridge($argv[1]);
        $transport = new Tests\Support\StubTransport($bridge);
        $app->instance(PhpAiBridge\Client::class, new PhpAiBridge\Client('http://bridge.invalid:8090', $bridge::TOKEN, 2000, $transport));
        config(['ai_bridge.url' => 'http://bridge.invalid:8090', 'ai_bridge.token' => $bridge::TOKEN,
            'sentiment.model_manifest_dir' => $argv[2], 'sentiment.batch_texts' => 1]);
        $status = $kernel->call('evaluation:predict', ['stage' => 'sentiment', '--input' => '-', '--output' => $argv[3]]);
        echo $kernel->output();
        exit($status);
        PHP;
    $process = new Process([PHP_BINARY, '-r', $script, $this->bridge->path, sentimentManifest(), $this->output], base_path());
    $process->setInput('{"id":"z","text":"Good"}'."\n".'{"id":"a","text":"Bad"}');
    $process->mustRun();
    expect(($this->rows)())->toBe([['id' => 'z', 'label' => 'positive'], ['id' => 'a', 'label' => 'negative']]);
});

it('predicts segment offsets with a local clause setting', function () {
    config(['segments.clauses' => false]);
    $line = '{"id":"a","text":"🙂 Good but bad"}';
    expect(($this->predict)('segment', $line, ['--clauses' => 'on']))->toBe(0)
        ->and(($this->rows)())->toBe([['id' => 'a', 'segments' => [['start' => 0, 'end' => 7], ['start' => 7, 'end' => 14]]]])
        ->and(config('segments.clauses'))->toBeFalse()
        ->and($this->transport->bodies)->toBe([])
        ->and(Artisan::output())->not->toContain('Good');
    unlink($this->output);
    unlink($this->output.'.json');
    expect(($this->predict)('segment', $line))->toBe(0)
        ->and(($this->rows)()[0]['segments'])->toBe([['start' => 0, 'end' => 14]])
        ->and(($this->predict)('segment', $line, ['--clauses' => 'yes']))->toBe(2)
        ->and(($this->predict)('embed', $line, ['--clauses' => 'off']))->toBe(2);
});

it('predicts packed embedding windows in input order', function () {
    config(['embedding.model_manifest_dir' => embeddingManifest(), 'embedding.window_chars' => 5, 'embedding.batch_texts' => 2]);
    $this->bridge->embedScript(['wrong_dimensions', 'ok']);
    $line = '{"id":"a","text":"One. Two."}'."\n".'{"id":"b","text":"Other"}';
    expect(($this->predict)('embed', $line))->toBe(0)
        ->and($this->bridge->embedBatches())->toBe([2, 2, 1])
        ->and(($this->rows)())->toBe([
            ['id' => 'a', 'vector' => base64_encode(pack('g*', ...StubBridge::vectorOf('One. ')))],
            ['id' => 'b', 'vector' => base64_encode(pack('g*', ...StubBridge::vectorOf('Other')))],
        ])
        ->and(bin2hex(substr(base64_decode(($this->rows)()[0]['vector'], true), 0, 16)))->toBe('397ea8bbc87c80bdbff496bdab040b3d')
        ->and(json_decode(Artisan::output(), true))->toMatchArray(ModelProvenance::embed() + ['model' => StubBridge::EMBED_MODEL])
        ->and(Artisan::output())->not->toContain('Other');
});

it('refuses invalid embedding answers without a partial file', function () {
    config(['embedding.model_manifest_dir' => embeddingManifest(), 'embedding.batch_texts' => 1]);
    $this->bridge->embedScript(['ok', 'zero_vector', 'zero_vector']);
    expect(($this->predict)('embed', '{"id":"a","text":"First"}'."\n".'{"id":"b","text":"Private"}'))->toBe(1)
        ->and(Artisan::output())->toContain('bridge_invalid_answer b')->not->toContain('Private')
        ->and(file_exists($this->output))->toBeFalse()
        ->and(file_exists($this->output.'.json'))->toBeFalse();
});

it('records prediction seconds for every stage', function () {
    config(['embedding.model_manifest_dir' => embeddingManifest()]);
    foreach (['mask', 'sentiment', 'segment', 'embed'] as $stage) {
        expect(($this->predict)($stage, '{"id":"a","text":"Good"}'))->toBe(0);
        $record = json_decode(file_get_contents($this->output.'.json'), true);
        expect($record['seconds'])->toBeGreaterThan(0);
        unlink($this->output);
        unlink($this->output.'.json');
    }
});
