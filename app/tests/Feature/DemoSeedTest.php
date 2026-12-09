<?php

use App\Console\Commands\DemoSeedCommand;
use App\Demo\BitextSample;
use App\Enums\Role;
use App\Models\Import;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * The demo seed on a hand-written file in the Bitext column layout: the same upload, import and
 * masking path as a person's file, against the stub bridge on the synchronous queue.
 */

beforeEach(function () {
    // A wait that never ends runs to its deadline on a fake clock, so no test here can hang on it.
    Sleep::fake();
    Sleep::syncWithCarbon();

    $this->owner = User::factory()->create(['email' => 'demo-owner@example.test']);
    $this->fixture = base_path('tests/Fixtures/bitext-layout.csv');
    $this->seed = function (array $options = []): array {
        $status = Artisan::call('demo:seed', $options + ['--owner' => 'demo-owner@example.test', '--file' => $this->fixture]);

        return [$status, Artisan::output()];
    };
    // Every row the seed and the import could have made, in any workspace.
    $this->made = fn (): array => [
        'workspaces' => count(TestCase::workspaceIds()),
        'memberships' => everywhere('memberships')->count(),
        'sources' => everywhere('sources')->count(),
        'imports' => everywhere('imports')->count(),
        'import_rows' => everywhere('import_rows')->count(),
        'comments' => everywhere('comments')->count(),
        'audit' => everywhere('audit_log')->count(),
    ];
    $this->demoIds = fn (): array => array_values(array_filter(TestCase::workspaceIds(), fn (int $id): bool => app(WorkspaceContext::class)->run($id, fn (): bool => (bool) Workspace::query()->whereKey($id)->value('demo'))));
    $this->temporaries = fn (): array => glob(sys_get_temp_dir().'/demo-seed-*') ?: [];
});

it('stores the sample as masked comments with the category and the intent as labels, through the upload, import and masking stages', function () {
    withMasking();
    stubBridge();

    [$status, $output] = ($this->seed)(['--rows' => '36', '--wait' => true]);

    $comments = everywhere('comments')->orderBy('id')->get();
    $texts = $comments->pluck('masked_text')->all();
    [$workspace] = ($this->demoIds)();

    expect($status)->toBe(0)
        ->and($comments)->toHaveCount(36)
        ->and($comments->pluck('workspace_id')->unique()->all())->toBe([$workspace])
        ->and(array_map(fn (string $labels): array => collect(json_decode($labels, true))->keys()->sort()->values()->all(), $comments->pluck('labels')->all()))->each->toBe(['category', 'intent'])
        ->and(collect($comments->pluck('labels')->all())->map(fn (string $labels): string => json_decode($labels, true)['intent'])->unique()->sort()->values()->all())
        ->toBe(['cancel_order', 'change_order', 'check_invoice', 'delivery_period', 'get_refund', 'track_refund'])
        ->and($texts)->toContain('send the invoice to [EMAIL]')
        ->and($texts)->toContain('i need to cancel an order made by [PER]')
        ->and(implode("\n", $texts))->not->toContain('grace@example.test')
        ->and(implode("\n", $texts))->not->toContain('Ada Lovelace')
        ->and(rowsOf(everywhere('imports')->value('id')))->each->toBe(['stored', null])
        ->and(everywhere('imports')->value('status'))->toBe('finished')
        ->and(everywhere('sources')->value('name'))->toBe(DemoSeedCommand::SOURCE_NAME)
        ->and(everywhere('memberships')->where('workspace_id', $workspace)->get(['user_id', 'role'])->map(fn (object $m): array => [$m->user_id, $m->role])->all())->toBe([[$this->owner->id, Role::Owner->value]])
        ->and($output)->toContain("workspace {$workspace}, source ")
        ->and($output)->toContain('36 rows sent')
        ->and($output)->toContain('finished: stored 36, quarantined 0, duplicate 0, pending 0');

    // The upload went the way of any finished import: gone from the disk.
    expect(everywhere('imports')->value('stored_name'))->toBeNull();
});

it('prints ids, counts and codes, and no text of the file', function () {
    withMasking();
    stubBridge();

    [, $first] = ($this->seed)(['--rows' => '36', '--wait' => true]);
    [, $again] = ($this->seed)(['--rows' => '36', '--wait' => true]);

    $handle = fopen($this->fixture, 'rb');
    fgetcsv($handle, null, ',', '"', '');
    $values = [];
    while (($record = fgetcsv($handle, null, ',', '"', '')) !== false) {
        // The message and the reply are text; the codes (category, intent, flags) may be printed.
        $values[] = $record[0];
        $values[] = $record[4];
    }
    fclose($handle);

    expect($values)->toHaveCount(72);

    foreach ([$first, $again] as $output) {
        foreach ($values as $value) {
            expect(str_contains($output, $value))->toBeFalse();
        }

        expect($output)->not->toContain('grace@example.test')->and($output)->not->toContain('Ada Lovelace');
    }
});

it('adds nothing and queues nothing when it runs again with the same number of rows', function () {
    [$status] = ($this->seed)(['--rows' => '20']);
    $before = ($this->made)();
    $stored = Bus::getFacadeRoot();

    // Every job is held back and recorded from here: a second run must queue none.
    Bus::fake();
    [$again, $output] = ($this->seed)(['--rows' => '20']);

    expect($status)->toBe(0)
        ->and($again)->toBe(0)
        ->and(($this->made)())->toBe($before)
        ->and($before['imports'])->toBe(1)
        ->and($before['import_rows'])->toBe(20)
        ->and(($this->demoIds)())->toHaveCount(1)
        ->and($output)->toContain('import '.everywhere('imports')->value('id').': 20 rows sent')
        ->and($output)->toContain('nothing new was queued');

    Bus::assertNothingDispatched();
    Bus::swap($stored);
});

it('makes a second import in the same workspace and source for another number of rows', function () {
    ($this->seed)(['--rows' => '10']);
    [$status] = ($this->seed)(['--rows' => '12']);

    expect($status)->toBe(0)
        ->and(($this->demoIds)())->toHaveCount(1)
        ->and(everywhere('sources')->count())->toBe(1)
        ->and(everywhere('imports')->orderBy('id')->pluck('rows_read')->all())->toBe([10, 12]);
});

it('takes the same rows on every run, spread over the file rather than its first rows', function () {
    $rows = BitextSample::read($this->fixture);
    $sample = BitextSample::sample($rows, 10);
    $intents = fn (array $chosen): array => array_values(array_unique(array_column($chosen, 2)));

    expect($rows)->toHaveCount(36)
        ->and(BitextSample::sample($rows, 10))->toBe($sample)
        ->and($sample)->not->toBe(array_slice($rows, 0, 10))
        ->and(count($intents($sample)))->toBeGreaterThan(count($intents(array_slice($rows, 0, 10))))
        // In the order of the file: each chosen row is found after the one before it.
        ->and(array_map(fn (array $row): int => array_search($row, $rows, true), $sample))->toBe(collect($sample)->map(fn (array $row): int => array_search($row, $rows, true))->sort()->values()->all());

    // Through the command, the stored rows are the masked sample's, not the first ten.
    withMasking();
    stubBridge();
    ($this->seed)(['--rows' => '10', '--wait' => true]);

    $stored = everywhere('comments')->orderBy('id')->pluck('labels')->map(fn (string $labels): string => json_decode($labels, true)['intent'])->all();

    expect($stored)->toBe(array_column($sample, 2));
});

it('refuses a number of rows below one, above the rows of the file, or not a whole number, and makes nothing', function (string $rows) {
    $before = ($this->made)();

    [$status, $output] = ($this->seed)(['--rows' => $rows]);

    expect($status)->toBe(2)
        ->and($output)->toMatch('/--rows/')
        ->and(($this->made)())->toBe($before);
})->with(['zero' => ['0'], 'negative' => ['-1'], 'text' => ['ten'], 'a fraction' => ['1.5'], 'more than the file' => ['37']]);

it('refuses an owner with no account, and makes nothing', function (string $email) {
    $before = ($this->made)();

    [$status, $output] = ($this->seed)(['--owner' => $email]);

    expect($status)->toBe(2)
        ->and($output)->toContain('--owner')
        ->and(($this->made)())->toBe($before);
})->with(['unknown' => ['nobody@example.test'], 'empty' => ['']]);

it('refuses a file without the Bitext columns, or that cannot be read, and makes nothing', function (string $content) {
    $file = tempnam(sys_get_temp_dir(), 'not-bitext-');
    file_put_contents($file, $content);
    $before = ($this->made)();

    try {
        [$status, $output] = ($this->seed)(['--file' => $file, '--rows' => '1']);
    } finally {
        unlink($file);
    }

    expect($status)->toBe(2)
        ->and($output)->not->toContain('a planted comment')
        ->and(($this->made)())->toBe($before);
})->with([
    'other columns' => ["comment,channel\na planted comment,email\n"],
    'a missing column' => ["instruction,category\na planted comment,ORDER\n"],
    'a row with other cells' => ["instruction,category,intent\na planted comment,ORDER\n"],
    'no rows' => ["instruction,category,intent\n"],
    'empty' => [''],
]);

it('refuses a file that is not there', function () {
    [$status, $output] = ($this->seed)(['--file' => sys_get_temp_dir().'/no-such-bitext-file.csv']);

    expect($status)->toBe(2)->and($output)->toContain('--file');
});

it('removes its temporary file after a run that succeeds and after one the import refuses', function () {
    $before = ($this->temporaries)();

    [$status] = ($this->seed)(['--rows' => '5']);

    expect($status)->toBe(0)->and(($this->temporaries)())->toBe($before);

    // Refused once the temporary file is written: larger than an upload may be.
    config(['imports.max_file_bytes' => 10]);
    [$refused, $output] = ($this->seed)(['--rows' => '6']);

    expect($refused)->toBe(1)
        ->and($output)->toContain('too_large')
        ->and(everywhere('imports')->count())->toBe(1)
        ->and(($this->temporaries)())->toBe($before);
});

it('leaves a workspace a person made with the same name alone, and makes its own', function () {
    $theirs = Workspace::factory()->create(['name' => DemoSeedCommand::WORKSPACE_NAME]);
    joinWorkspace($theirs, $this->owner, Role::Owner);
    $theirSource = sourceIn($theirs, DemoSeedCommand::SOURCE_NAME);

    [$status] = ($this->seed)(['--rows' => '5']);
    [$demo] = ($this->demoIds)();

    expect($status)->toBe(0)
        ->and($demo)->not->toBe($theirs->id)
        ->and(app(WorkspaceContext::class)->run($theirs->id, fn (): array => Workspace::query()->findOrFail($theirs->id)->only(['name', 'demo'])))->toBe(['name' => DemoSeedCommand::WORKSPACE_NAME, 'demo' => false])
        ->and(everywhere('sources')->where('workspace_id', $theirs->id)->pluck('id')->all())->toBe([$theirSource->id])
        ->and(everywhere('imports')->where('workspace_id', $theirs->id)->count())->toBe(0)
        ->and(everywhere('imports')->where('workspace_id', $demo)->count())->toBe(1);
});

it('cannot be pointed at a workspace by a request: the marker is not something the API sets', function () {
    $actor = actor(Role::Owner);

    call($actor->token, 'POST', 'api/v1/workspaces', ['name' => 'Mine', 'demo' => true])->assertCreated();
    call($actor->token, 'PATCH', "api/v1/workspaces/{$actor->workspace->id}", ['name' => 'Renamed', 'demo' => true])->assertOk();

    expect(($this->demoIds)())->toBe([]);
});

it('reports a paused import and ends with its own status instead of waiting', function () {
    withMasking();
    stubBridge();
    // No model manifests: masking pauses at its first row.
    config(['masking.model_manifest_dir' => '']);

    [$status, $output] = ($this->seed)(['--rows' => '5', '--wait' => true]);

    expect($status)->toBe(DemoSeedCommand::PAUSED)
        ->and($output)->toContain('is paused')
        ->and($output)->toContain('pending 5');

    // Reported at the first look, not after waiting.
    Sleep::assertNeverSlept();
});

it('stops following after the time it was given, and says so, with its temporary file already gone', function () {
    $before = ($this->temporaries)();
    $during = [];
    Sleep::whenFakingSleep(function () use (&$during): void {
        $during[] = ($this->temporaries)();
    });

    // Masking is held back by the tests' set-up, so the import stays parsed with every row pending.
    [$status, $output] = ($this->seed)(['--rows' => '5', '--wait' => true, '--wait-seconds' => '12']);

    expect($status)->toBe(DemoSeedCommand::TIMED_OUT)
        ->and($output)->toContain('has not ended within 12 seconds (status parsed)')
        // While it waits, the sample is on the upload disk only.
        ->and($during)->toBe([$before, $before, $before]);

    Sleep::assertSequence([Sleep::for(5)->seconds(), Sleep::for(5)->seconds(), Sleep::for(2)->seconds()]);
});

it('reports an import that masking holds for a person, and ends with its own status', function () {
    Sleep::whenFakingSleep(function (): void {
        // What masking writes when a row keeps timing out: the line and the code, all four columns or none.
        Import::query()->update(['mask_hold_id' => (string) Str::uuid(), 'mask_held_line' => 3, 'mask_held_reason' => 'mask_timed_out', 'mask_held_at' => now()->utc()]);
    });

    [$status, $output] = ($this->seed)(['--rows' => '5', '--wait' => true]);

    expect($status)->toBe(DemoSeedCommand::PAUSED)
        ->and($output)->toContain('is held: masking waits for a person to skip or resume line 3 (mask_timed_out)');
});

it('reports an import that failed, with its reason and counts, and ends with a failure', function () {
    config(['imports.max_rows' => 2]);

    [$status, $output] = ($this->seed)(['--rows' => '5', '--wait' => true]);

    expect($status)->toBe(1)
        ->and(everywhere('imports')->value('status'))->toBe('failed')
        ->and($output)->toContain('failed (too_many_rows)')
        ->and($output)->toMatch('/stored \d+, quarantined \d+, duplicate \d+, pending \d+/');
});

it('starts an import an earlier run left uploaded, and leaves alone one another run started meanwhile', function () {
    // A new file asks the guard for the source, the upload and the start; the start is refused once.
    $asked = (object) ['times' => 0, 'start' => 3, 'onStart' => fn (): ?bool => false];
    Gate::before(function () use ($asked): ?bool {
        return ++$asked->times === $asked->start ? ($asked->onStart)() : null;
    });

    [$stopped] = ($this->seed)(['--rows' => '5']);

    expect($stopped)->toBe(1)
        ->and(everywhere('imports')->pluck('status')->all())->toBe(['uploaded']);

    // A file met before is answered before the upload's transaction, so the start is the second question.
    // Another run starts the import just then: this one follows the same import.
    $asked->times = 0;
    $asked->start = 2;
    $asked->onStart = function (): ?bool {
        Import::query()->update(['status' => 'queued', 'queued_at' => now()->utc()]);

        return null;
    };
    [$raced, $output] = ($this->seed)(['--rows' => '5']);

    // The other run's write is made inside this run's start, so the refused start rolls it back with its own.
    expect($raced)->toBe(0)
        ->and($output)->toContain('nothing new was queued')
        ->and(everywhere('imports')->pluck('status')->all())->toBe(['uploaded']);

    // And with no other run, the left-over upload is started by the next one.
    $asked->times = 0;
    $asked->onStart = fn (): ?bool => null;
    [$resumed, $output] = ($this->seed)(['--rows' => '5']);

    expect($resumed)->toBe(0)
        ->and($output)->not->toContain('nothing new was queued')
        ->and(everywhere('imports')->pluck('status')->all())->toBe(['parsed'])
        ->and(everywhere('import_rows')->count())->toBe(5);
});

it('makes its own demo workspace for an account that is only an editor or a viewer of another account\'s', function (Role $role) {
    User::factory()->create(['email' => 'other-owner@example.test']);
    ($this->seed)(['--owner' => 'other-owner@example.test', '--rows' => '5']);
    [$theirs] = ($this->demoIds)();
    joinWorkspace(app(WorkspaceContext::class)->run($theirs, fn (): Workspace => Workspace::query()->findOrFail($theirs)), $this->owner, $role);
    $theirImports = everywhere('imports')->where('workspace_id', $theirs)->pluck('id')->all();

    [$status] = ($this->seed)(['--rows' => '6']);
    $ids = ($this->demoIds)();
    $ours = array_values(array_diff($ids, [$theirs]));

    expect($status)->toBe(0)
        ->and($ids)->toHaveCount(2)
        ->and(everywhere('imports')->where('workspace_id', $theirs)->pluck('id')->all())->toBe($theirImports)
        ->and(everywhere('imports')->where('workspace_id', $ours[0])->pluck('rows_read')->all())->toBe([6])
        ->and(everywhere('memberships')->where('workspace_id', $ours[0])->get(['user_id', 'role'])->map(fn (object $m): array => [$m->user_id, $m->role])->all())->toBe([[$this->owner->id, Role::Owner->value]]);
})->with([Role::Editor, Role::Viewer]);
