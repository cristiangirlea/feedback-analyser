<?php

use App\Masking\ModelProvenance;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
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
