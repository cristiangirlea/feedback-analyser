<?php

use App\Enums\Role;
use App\Jobs\EmbedWorkspaceJob;
use App\Models\RegisteredModel;
use App\Segmentation\Segmenter;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/*
 * `segments:backfill` beside the other writers of a workspace's comments: a source deletion, an
 * import storing comments, the embedding stage writing a vector, another run of the command. A
 * second connection stands for the other side, as raw statements in the order the app takes its
 * locks. It comes in the middle of a batch, where it must wait at the workspace row with nothing
 * in hand, and between two batches, where it goes through. A lock timeout on every connection
 * turns a wait into an error the test sees, so nothing can hang.
 */

const BACKFILL_WORKSPACE_LOCK = '/^select \* from "workspaces" where .* for update$/';

beforeEach(function () {
    $this->artisan('migrate', ['--database' => 'migration'])->assertSuccessful();

    config(['database.connections.second' => config('database.connections.pgsql')]);
    TestCase::assertTestDatabase(TestCase::connectedDatabase($this->app, 'second'));
    $this->other = DB::connection('second');
    DB::statement("set lock_timeout = '400ms'");
    $this->other->statement("set lock_timeout = '400ms'");
    config(['segments.clauses' => true, 'segments.default_language' => 'en']);
    Bus::fake([EmbedWorkspaceJob::class]);

    $this->owner = actor(Role::Owner);
    $this->workspace = $this->owner->workspace->id;
    $this->kept = sourceIn($this->owner->workspace);
    $this->deleted = sourceIn($this->owner->workspace);
    $this->texts = ['Prices went up, however the service stayed good.', 'The parcel was late; support was kind.', 'Short one, but fine.', 'The box was crushed – but fixed.'];
    // With a batch of 2: the first batch is comments 0 and 1, the second 2 and 3. The sources given are by index.
    $this->seed = function (array $deleted = []): void {
        $this->comments = [];

        foreach ($this->texts as $index => $text) {
            $this->comments[] = commentIn($this->owner->workspace, in_array($index, $deleted, true) ? $this->deleted : $this->kept, $text);
        }
    };

    $this->backfill = function (): array {
        $code = Artisan::call('segments:backfill', ['--workspace' => $this->workspace, '--batch' => 2]);

        return [$code, Artisan::output()];
    };
    // Runs the callback just before the nth statement of the command's connection that matches the pattern.
    $this->before = function (string $pattern, int $nth, Closure $callback): void {
        $seen = 0;
        DB::connection()->beforeExecuting(function (string $query) use (&$seen, $pattern, $nth, $callback): void {
            if (preg_match($pattern, $query) === 1 && ++$seen === $nth) {
                $callback();
            }
        });
    };
    // The other side's work in one transaction: the name of the step it failed at and the SQLSTATE, or [null, null] once committed.
    $this->attempt = function (Closure $steps): array {
        enterWorkspace($this->other, $this->workspace);
        $this->other->beginTransaction();
        $step = null;

        try {
            $steps(function (string $name) use (&$step): void {
                $step = $name;
            });
            $this->other->commit();

            return [null, null];
        } catch (QueryException $e) {
            $this->other->rollBack();

            return [$step, (string) $e->getCode()];
        }
    };
    $this->lockWorkspace = function (Closure $step): void {
        $step('workspace');
        $this->other->select('select id from workspaces where id = ? for update', [$this->workspace]);
    };
    $this->segmentRows = fn (): array => everywhere('segments')->orderBy('comment_id')->orderBy('ordinal')->get()
        ->map(fn (object $row): array => [$row->comment_id, $row->ordinal, $row->start_offset, $row->end_offset, $row->masked_text])->all();
    $this->expected = function (array $indexes): array {
        $rows = [];

        foreach ($indexes as $index) {
            foreach (app(Segmenter::class)->segment($this->texts[$index], null) as $segment) {
                $rows[] = [$this->comments[$index]->id, $segment->ordinal, $segment->start, $segment->end, $segment->text];
            }
        }

        return $rows;
    };
    $this->writeSegments = function (int $commentId, string $text): void {
        foreach (app(Segmenter::class)->segment($text, null) as $segment) {
            $this->other->insert(
                'insert into segments (workspace_id, comment_id, ordinal, start_offset, end_offset, masked_text) values (?, ?, ?, ?, ?, ?)',
                [$this->workspace, $commentId, $segment->ordinal, $segment->start, $segment->end, $segment->text],
            );
        }
    };
});

afterEach(function () {
    while ($this->other->transactionLevel() > 0) {
        $this->other->rollBack();
    }

    asOwner()->statement("set lock_timeout = '2s'");
    // The model registry sits above the workspaces, so its rows go by name.
    asOwner()->statement('truncate table users, workspaces, models restart identity cascade');
    DB::disconnect('second');
});

it('lets a source deletion begun in the middle of a batch wait at the workspace row with nothing in hand, and go through between batches', function () {
    // Comments 1 and 2, one in each batch, belong to the source that is deleted.
    ($this->seed)([1, 2]);

    // As SourceDeletion does it, under the controller's lock of the workspace.
    $delete = fn () => ($this->attempt)(function (Closure $step): void {
        ($this->lockWorkspace)($step);
        $step('source');
        $this->other->select('select id from sources where id = ? for update', [$this->deleted->id]);
        $step('imports');
        $this->other->select('select id from imports where source_id = ? order by id for update', [$this->deleted->id]);
        $step('comments');
        $this->other->delete('delete from comments where source_id = ?', [$this->deleted->id]);
        $step('delete source');
        $this->other->delete('delete from sources where id = ?', [$this->deleted->id]);
    });
    $tries = [];
    // The first batch has read its comments and is about to write their segments.
    ($this->before)('/^insert into "segments"/', 1, function () use (&$tries, $delete): void {
        $tries[] = $delete();
    });
    // The first batch has committed; the second has read its comments and not yet locked anything.
    ($this->before)(BACKFILL_WORKSPACE_LOCK, 2, function () use (&$tries, $delete): void {
        $tries[] = $delete();
    });

    [$code, $output] = ($this->backfill)();

    expect($tries)->toBe([['workspace', '55P03'], [null, null]])
        ->and($code)->toBe(0)
        ->and($output)->toContain('comments segmented: 3', 'comments still without segments: 0')
        ->and(everywhere('comments')->orderBy('id')->pluck('id')->all())->toBe([$this->comments[0]->id, $this->comments[3]->id])
        ->and(($this->segmentRows)())->toBe(($this->expected)([0, 3]));
});

it('lets an import storing a comment wait at the workspace row in the middle of a batch, and store it with its segments between batches', function () {
    ($this->seed)();
    $stored = null;
    $store = function () use (&$stored): array {
        return ($this->attempt)(function (Closure $step) use (&$stored): void {
            ($this->lockWorkspace)($step);
            $step('source');
            $this->other->select('select id from sources where id = ? for update', [$this->kept->id]);
            $step('comment');
            $stored = (int) $this->other->selectOne(
                'insert into comments (workspace_id, source_id, masked_text, dedup_key) values (?, ?, ?, ?) returning id',
                [$this->workspace, $this->kept->id, 'Stored by the import, but late.', bin2hex(random_bytes(32))],
            )->id;
            $step('segments');
            ($this->writeSegments)($stored, 'Stored by the import, but late.');
        });
    };
    $tries = [];
    ($this->before)('/^insert into "segments"/', 1, function () use (&$tries, $store): void {
        $tries[] = $store();
    });
    ($this->before)(BACKFILL_WORKSPACE_LOCK, 2, function () use (&$tries, $store): void {
        $tries[] = $store();
    });

    [$code, $output] = ($this->backfill)();

    $imported = array_map(
        fn ($segment): array => [$stored, $segment->ordinal, $segment->start, $segment->end, $segment->text],
        app(Segmenter::class)->segment('Stored by the import, but late.', null),
    );

    expect($tries)->toBe([['workspace', '55P03'], [null, null]])
        ->and($code)->toBe(0)
        ->and($output)->toContain('comments segmented: 4', 'comments still without segments: 0')
        ->and(($this->segmentRows)())->toBe([...($this->expected)([0, 1, 2, 3]), ...$imported]);
});

it('lets the embedding stage wait at the workspace row in the middle of a batch, and a vector it writes between batches skips no comment', function () {
    ($this->seed)();
    $model = RegisteredModel::query()->create(['task' => 'embed', 'name' => 'test/embedder', 'revision' => str_repeat('1', 40), 'file_hash' => str_repeat('2', 64)]);
    $vector = '['.implode(',', array_fill(0, 384, '0.1')).']';
    // A vector of comment 2, which the second batch has read: its insert shares the comment's key.
    $embed = fn () => ($this->attempt)(function (Closure $step) use ($model, $vector): void {
        ($this->lockWorkspace)($step);
        $step('vector');
        $this->other->insert('insert into embeddings (workspace_id, comment_id, model_id, embedding) values (?, ?, ?, ?)', [$this->workspace, $this->comments[2]->id, $model->id, $vector]);
    });
    $tries = [];
    ($this->before)('/^insert into "segments"/', 1, function () use (&$tries, $embed): void {
        $tries[] = $embed();
    });
    ($this->before)(BACKFILL_WORKSPACE_LOCK, 2, function () use (&$tries, $embed): void {
        $tries[] = $embed();
    });

    [$code, $output] = ($this->backfill)();

    expect($tries)->toBe([['workspace', '55P03'], [null, null]])
        ->and($code)->toBe(0)
        ->and($output)->toContain('comments segmented: 4', 'comments still without segments: 0')
        ->and(($this->segmentRows)())->toBe(($this->expected)([0, 1, 2, 3]))
        ->and(everywhere('embeddings')->pluck('comment_id')->all())->toBe([$this->comments[2]->id]);
});

it('leaves a comment whose segments another run committed after the batch read it and before the batch locked, and writes each segment once', function () {
    ($this->seed)();
    $tries = [];
    // Another run of the command, which takes the workspace row first too, segments comment 0 and commits.
    ($this->before)(BACKFILL_WORKSPACE_LOCK, 1, function () use (&$tries): void {
        $tries[] = ($this->attempt)(function (Closure $step): void {
            ($this->lockWorkspace)($step);
            $step('segments');
            ($this->writeSegments)($this->comments[0]->id, $this->texts[0]);
        });
    });

    [$code, $output] = ($this->backfill)();

    expect($tries)->toBe([[null, null]])
        ->and($code)->toBe(0)
        ->and($output)->toContain('comments segmented: 3', 'comments still without segments: 0')
        ->and(($this->segmentRows)())->toBe(($this->expected)([0, 1, 2, 3]));
});

it('waits for the workspace row another writer holds when the batch asks for it, then segments every comment once', function () {
    ($this->seed)();
    // Longer than the holder watches for the wait, so the backfill waits it out; a hold that never ends still turns into an error.
    DB::statement("set lock_timeout = '5s'");
    $backfill = (int) DB::scalar('select pg_backend_pid()');
    // The whole child, from its start to its end, within this; past it the child is killed by its handle.
    $deadline = microtime(true) + 20;
    $process = null;
    $pipes = [];
    $out = '';
    $errors = '';
    // Reads what the child writes until its output holds the line given, it ends, or the deadline passes.
    $read = function (?string $line) use (&$pipes, &$out, &$errors, $deadline): void {
        foreach ([1, 2] as $index) {
            stream_set_blocking($pipes[$index], false);
        }

        while (($line === null || ! str_contains($out, $line."\n")) && ! feof($pipes[1]) && ($left = $deadline - microtime(true)) > 0) {
            $ready = [$pipes[1], $pipes[2]];
            $none = null;

            if (stream_select($ready, $none, $none, (int) $left, (int) (fmod($left, 1) * 1e6)) > 0) {
                $out .= (string) stream_get_contents($pipes[1]);
                $errors .= (string) stream_get_contents($pipes[2]);
            }
        }
    };
    $exit = null;

    try {
        // Any spelling of the row lock: the backfill must ask for it, whatever it adds.
        ($this->before)('/^select \* from "workspaces" where .* for update/', 1, function () use (&$process, &$pipes, $read): void {
            // A process of its own holds the row, as the other writers take it, and commits once it has seen this one wait.
            $process = proc_open([PHP_BINARY, base_path('tests/Concurrency/workspace_holder.php'), (string) $this->workspace], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), getenv());
            $read('held');
        });

        [$code, $output] = ($this->backfill)();
        $read(null);
    } finally {
        // Whatever happened above, the child is gone before the teardown empties the tables.
        if (is_resource($process)) {
            while (($status = proc_get_status($process))['running'] && microtime(true) < $deadline) {
                usleep(20000);
            }

            if ($status['running']) {
                proc_terminate($process, 9);
            } else {
                $exit = $status['exitcode'];
            }

            foreach ($pipes as $pipe) {
                fclose($pipe);
            }

            proc_close($process);
        }
    }

    // The child saw this test's session, the one the backfill runs on, wait on its lock.
    expect([$out, $errors, $exit])->toBe(["held\nblocked {$backfill}\ncommitted\n", '', 0])
        ->and($code)->toBe(0)
        ->and($output)->toContain('comments segmented: 4', 'comments still without segments: 0')
        ->and(($this->segmentRows)())->toBe(($this->expected)([0, 1, 2, 3]));
});
