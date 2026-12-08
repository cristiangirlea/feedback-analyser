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
    if ((string) getenv('BRIDGE_URL') === '' || (string) getenv('BRIDGE_TOKEN') === '') {
        throw new RuntimeException('These tests need a bridge worker: set BRIDGE_URL and BRIDGE_TOKEN, or run CHECK_BRIDGE=1 bash scripts/check_app.sh.');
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
    $model = DB::table('models')->value('name');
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

    expect(importOf($editor, $import)->status->value)->toBe('finished')
        ->and($comments)->toHaveCount(4)
        ->and(rowsOf($import))->toBe([2 => ['stored', null], 3 => ['stored', null], 4 => ['stored', null], 5 => ['stored', null]])
        ->and($spans->where('label', 'PER')->whereNotNull('model_id')->count())->toBeGreaterThan(0)
        ->and(Storage::disk('uploads')->allFiles())->toBe([]);

    foreach ($planted as $value) {
        expect(str_contains($stored, $value))->toBeFalse("stored unmasked: {$value}");
    }
})->group('bridge');
