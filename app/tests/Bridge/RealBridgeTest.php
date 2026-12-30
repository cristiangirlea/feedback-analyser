<?php

use App\Enums\Role;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/*
 * Against the real bridge worker with its models, which the ordinary run does not have:
 * `CHECK_BRIDGE=1 bash scripts/check_app.sh` starts one and runs this folder, with BRIDGE_URL
 * and BRIDGE_TOKEN pointing at it. The names, emails and phone numbers are invented.
 */

beforeEach(function () {
    if ((string) getenv('BRIDGE_URL') === '' || (string) getenv('BRIDGE_TOKEN') === '' || (string) getenv('MASK_MODEL_MANIFEST_DIR') === '') {
        throw new RuntimeException('These tests need a bridge worker and its models: set BRIDGE_URL, BRIDGE_TOKEN and MASK_MODEL_MANIFEST_DIR, or run CHECK_BRIDGE=1 bash scripts/check_app.sh.');
    }

    withMasking();
    config(['queue.default' => 'database', 'cache.default' => 'database', 'masking.task_timeout_ms' => 60000, 'masking.job_timeout' => 300, 'masking.job_seconds' => 240]);
    Cache::forgetDriver('database');
});

it('stores comments masked by the real bridge: emails and phone numbers by rule, names by its model', function () {
    $editor = actor(Role::Editor);
    $source = sourceIn($editor->workspace);
    $padding = str_repeat('The parcel arrived late and the box was damaged on one side. ', 140);
    $texts = [
        'Hello, I am Maria Schmidt and my email is maria.schmidt@example.com. Call me on +44 20 7946 0958.',
        'John Carter here. Write to j.carter@example.org or ring 020 7946 0018 any time.',
        'The courier, Peter Novak, was kind, but the order came a week late.',
        // Longer than the bridge takes in one text: masked in pieces cut at sentences.
        $padding.'In the end Laura Bennett from support wrote to laura.bennett@example.net and sorted it out.',
    ];
    $planted = ['maria.schmidt@example.com', '+44 20 7946 0958', 'j.carter@example.org', '020 7946 0018', 'laura.bennett@example.net'];
    $names = ['Maria Schmidt', 'John Carter', 'Peter Novak', 'Laura Bennett'];
    $csv = "comment\n".implode("\n", array_map(fn (string $text): string => '"'.$text.'"', $texts))."\n";

    $started = microtime(true);
    $import = importFile($editor, $source, $csv);
    Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0, '--timeout' => 600]);
    $seconds = microtime(true) - $started;

    $comments = everywhere('comments')->orderBy('id')->pluck('masked_text')->all();
    $stored = implode("\n", $comments);
    $spans = everywhere('mask_spans')->get();
    $model = DB::table('models')->where('task', 'redact')->value('name');
    $maskedNames = array_values(array_filter($names, fn (string $name): bool => ! str_contains($stored, $name)));

    fwrite(STDERR, sprintf(
        "\nreal bridge: %d comments masked in %.1f s (the longest %d characters); model %s\n  spans by label: %s\n  names masked: %s of %s\n%s\n",
        count($comments),
        $seconds,
        mb_strlen($texts[3]),
        (string) $model,
        json_encode($spans->countBy('label')->sortKeys()->all()),
        implode(', ', $maskedNames) ?: 'none',
        implode(', ', $names),
        implode("\n", array_map(fn (string $text): string => '  '.mb_strimwidth($text, 0, 140, '...').(mb_strlen($text) > 140 ? ' ... '.mb_substr($text, -90) : ''), $comments)),
    ));

    $registered = DB::table('models')->where('task', 'redact')->first();

    // The revisions and file hashes the model fetch checked, read from its manifests.
    expect($registered->revision)->toMatch('/\AXenova\/bert-base-NER@[0-9a-f]{40},Xenova\/bert-base-NER-uncased@[0-9a-f]{40}\z/')
        ->and(explode(',', $registered->file_hash))->toHaveCount(4)
        ->and($registered->file_hash)->toMatch('/\A(redact(-uncased)?\/(model\.onnx|tokenizer\.json):[0-9a-f]{64},?){4}\z/');

    expect(importOf($editor, $import)->status->value)->toBe('finished')
        ->and($comments)->toHaveCount(4)
        ->and(rowsOf($import))->toBe([2 => ['stored', null], 3 => ['stored', null], 4 => ['stored', null], 5 => ['stored', null]])
        ->and($spans->where('label', 'PER')->whereNotNull('model_id')->count())->toBeGreaterThan(0)
        ->and(Storage::disk('uploads')->allFiles())->toBe([]);

    foreach ($planted as $value) {
        expect(str_contains($stored, $value))->toBeFalse("stored unmasked: {$value}");
    }
})->group('bridge');

it('classifies the stored comments and segments with the real bridge', function () {
    $editor = actor(Role::Editor);
    $source = sourceIn($editor->workspace);
    config(['sentiment.model_manifest_dir' => getenv('MASK_MODEL_MANIFEST_DIR')]);
    $import = importFile($editor, $source, "comment\nI absolutely love this wonderful product!\nThis is the worst service I have ever received.\n");
    Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0, '--max-jobs' => 30, '--timeout' => 600]);

    expect(importOf($editor, $import)->status->value)->toBe('finished');
    $comments = everywhere('comments')->orderBy('id')->get();
    $segments = everywhere('segments')->orderBy('id')->get();
    $labels = everywhere('sentiments')->get();
    expect($comments)->toHaveCount(2)
        ->and($segments)->toHaveCount(2)
        ->and($labels)->toHaveCount(4);

    foreach (['positive', 'negative'] as $index => $expected) {
        expect($labels->sole('comment_id', $comments[$index]->id)->label)->toBe($expected)
            ->and($labels->sole('segment_id', $segments[$index]->id)->label)->toBe($expected);
    }
})->group('bridge');
