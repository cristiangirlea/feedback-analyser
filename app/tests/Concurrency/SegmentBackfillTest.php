<?php

use App\Enums\Role;
use App\Jobs\EmbedWorkspaceJob;
use App\Segmentation\Segmenter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/*
 * `segments:backfill` beside other work on the same comments. A second connection stands for
 * the other side, in flight at the moment the command picks its batch: another run of the
 * command, or the embedding stage writing a comment's vector. A short lock timeout turns a wait
 * into an error the test sees.
 */

beforeEach(function () {
    $this->artisan('migrate', ['--database' => 'migration'])->assertSuccessful();

    config(['database.connections.second' => config('database.connections.pgsql')]);
    TestCase::assertTestDatabase(TestCase::connectedDatabase($this->app, 'second'));
    $this->other = DB::connection('second');
    DB::statement("set lock_timeout = '400ms'");
    config(['segments.clauses' => true, 'segments.default_language' => 'en']);
    Bus::fake([EmbedWorkspaceJob::class]);

    $this->owner = actor(Role::Owner);
    $this->workspace = $this->owner->workspace->id;
    $source = sourceIn($this->owner->workspace);
    $this->texts = ['Prices went up, however the service stayed good.', 'The parcel was late; support was kind.', 'Short one.', 'The box was crushed – but fixed.'];
    $this->comments = array_map(fn (string $text) => commentIn($this->owner->workspace, $source, $text), $this->texts);
    $this->backfill = function (): array {
        $code = Artisan::call('segments:backfill', ['--workspace' => $this->workspace, '--batch' => 2]);

        return [$code, Artisan::output()];
    };
    // Runs the callback on the second connection once, just before the command picks and locks its first batch.
    $this->beforePick = function (Closure $callback): void {
        $done = false;
        DB::connection()->beforeExecuting(function (string $query) use (&$done, $callback): void {
            // Any row lock on the comments, so a change of the lock the command takes still meets the other side.
            if (! $done && preg_match('/from "comments" .* for (no key )?update/', $query) === 1) {
                $done = true;
                enterWorkspace($this->other, $this->workspace);
                $this->other->beginTransaction();
                $callback();
            }
        });
    };
    $this->segmentRows = fn (): array => everywhere('segments')->orderBy('comment_id')->orderBy('ordinal')->get()
        ->map(fn (object $row): array => [$row->comment_id, $row->ordinal, $row->start_offset, $row->end_offset, $row->masked_text])->all();
    $this->expected = function (): array {
        $rows = [];

        foreach ($this->comments as $index => $comment) {
            foreach (app(Segmenter::class)->segment($this->texts[$index], null) as $segment) {
                $rows[] = [$comment->id, $segment->ordinal, $segment->start, $segment->end, $segment->text];
            }
        }

        return $rows;
    };
});

afterEach(function () {
    while ($this->other->transactionLevel() > 0) {
        $this->other->rollBack();
    }

    asOwner()->statement('truncate table users, workspaces restart identity cascade');
    DB::disconnect('second');
});

it('leaves a comment another run is segmenting to that run, without waiting, and writes each segment once', function () {
    $first = $this->comments[0];

    // The other run has picked the first comment and written its segments, not yet committed.
    ($this->beforePick)(function () use ($first): void {
        $this->other->select('select id from comments where id = ? for no key update', [$first->id]);

        foreach (app(Segmenter::class)->segment($first->masked_text, null) as $segment) {
            $this->other->insert(
                'insert into segments (workspace_id, comment_id, ordinal, start_offset, end_offset, masked_text) values (?, ?, ?, ?, ?, ?)',
                [$this->workspace, $first->id, $segment->ordinal, $segment->start, $segment->end, $segment->text],
            );
        }
    });

    [$code, $output] = ($this->backfill)();

    expect($code)->toBe(0)
        ->and($output)->toContain('comments segmented: 3', 'comments still without segments: 1');

    $this->other->commit();
    [$again, $againOutput] = ($this->backfill)();

    expect($again)->toBe(0)
        ->and($againOutput)->toContain('comments segmented: 0', 'comments still without segments: 0')
        ->and(($this->segmentRows)())->toBe(($this->expected)());
});

it('segments a comment whose vector the embedding stage is writing, which only shares its key', function () {
    // An embedding's insert takes this lock on the comment it references.
    ($this->beforePick)(fn () => $this->other->select('select id from comments where id = ? for key share', [$this->comments[0]->id]));

    [$code, $output] = ($this->backfill)();

    // The other side held its lock while the command ran.
    expect($this->other->transactionLevel())->toBe(1)
        ->and($code)->toBe(0)
        ->and($output)->toContain('comments segmented: 4', 'comments still without segments: 0')
        ->and(($this->segmentRows)())->toBe(($this->expected)());
});
