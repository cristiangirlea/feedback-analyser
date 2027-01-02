<?php

use App\Enums\Role;
use App\Imports\DedupKeys;
use App\Imports\ImportProcessor;
use App\Imports\MappedRow;
use App\Jobs\ImportFileJob;
use App\Jobs\MaskImportJob;
use App\Jobs\RetainCommentsJob;
use App\Support\WorkspaceContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/*
 * The import worker and the deletion of a source take their locks in one order: the workspace
 * row, the source, the import. A second connection stands for a deletion in flight that holds
 * the workspace row. A worker that locked the source or the import first would then sit on a
 * row the deletion needs, while its own insert waits for the workspace the deletion holds: the
 * two would wait for each other. So the worker must wait at the workspace row with nothing in hand.
 */

beforeEach(function () {
    $this->artisan('migrate', ['--database' => 'migration'])->assertSuccessful();

    config(['database.connections.second' => config('database.connections.pgsql')]);
    TestCase::assertTestDatabase(TestCase::connectedDatabase($this->app, 'second'));
    $this->other = DB::connection('second');
    DB::statement("set lock_timeout = '400ms'");
    Storage::fake('uploads');
    // The job is run by hand below, as a worker would run it; the masking that follows is not this test's.
    Bus::fake([ImportFileJob::class, MaskImportJob::class]);

    $this->owner = actor(Role::Owner);
    $this->workspace = $this->owner->workspace->id;
    $this->source = sourceIn($this->owner->workspace);
    $this->import = importFile($this->owner, $this->source, "comment\none\ntwo\nthree\n");
    $this->run = fn (): string => app(WorkspaceContext::class)->run($this->workspace, fn (): string => app(ImportProcessor::class)->run($this->import, microtime(true) + 60));

    // Every row lock the application takes on the three tables, in the order it takes them.
    $this->locks = [];
    DB::listen(function (QueryExecuted $query): void {
        if (preg_match('/^select .* from "(workspaces|sources|imports)".* for update$/', $query->sql, $match) === 1) {
            $this->locks[] = $match[1];
        }
    });
});

afterEach(function () {
    while ($this->other->transactionLevel() > 0) {
        $this->other->rollBack();
    }

    asOwner()->statement('truncate table users, workspaces restart identity cascade');
    DB::disconnect('second');
});

it('makes the worker wait at the workspace row with nothing in hand while a deletion holds it, so the two cannot wait for each other', function () {
    // The deletion in flight: it holds the workspace row and is about to take the source.
    enterWorkspace($this->other, $this->workspace);
    $this->other->beginTransaction();
    $this->other->select('select id from workspaces where id = ? for update', [$this->workspace]);

    // The worker gives up at the workspace row after the lock timeout, having locked nothing before it.
    expect($this->run)->toThrow(QueryException::class, '55P03')
        ->and($this->locks)->toBe([]);

    // So the deletion gets the source and the import without waiting, and goes through.
    $this->other->select('select id from sources where id = ? for update nowait', [$this->source->id]);
    $this->other->select('select id from imports where id = ? for update nowait', [$this->import]);
    $this->other->delete('delete from sources where id = ?', [$this->source->id]);
    $this->other->commit();

    // The worker comes back to an import that is gone, and ends quietly.
    expect(($this->run)())->toBe(ImportProcessor::DONE)
        ->and(everywhere('imports')->count())->toBe(0)
        ->and(everywhere('import_rows')->count())->toBe(0);
});

it('lets the worker write once the deletion was abandoned', function () {
    enterWorkspace($this->other, $this->workspace);
    $this->other->beginTransaction();
    $this->other->select('select id from workspaces where id = ? for update', [$this->workspace]);

    expect($this->run)->toThrow(QueryException::class, '55P03');

    $this->other->rollBack();

    expect(($this->run)())->toBe(ImportProcessor::DONE)
        ->and(array_keys(rowsOf($this->import)))->toBe([2, 3, 4]);
});

it('ends quietly when another attempt at the same import wrote a batch after this one claimed it', function () {
    config(['imports.batch_rows' => 2]);
    $attempts = 0;

    // The other attempt, on its own connection: right after this one's claim is committed, it
    // writes the first batch and moves the place in the file, as a second job for the import would.
    $other = function (): void {
        enterWorkspace($this->other, $this->workspace);
        $this->other->beginTransaction();

        foreach ([2 => 'a', 3 => 'b'] as $line => $key) {
            $this->other->insert('insert into import_rows (workspace_id, import_id, line_number, dedup_key, status) values (?, ?, ?, ?, ?)', [$this->workspace, $this->import, $line, str_repeat($key, 64), 'pending']);
        }

        $this->other->update('update imports set resume_offset = ?, resume_line = 3, rows_read = 2, rows_new = 2 where id = ?', [strlen("comment\none\ntwo\n"), $this->import]);
        $this->other->commit();
    };
    Event::listen(TransactionCommitted::class, function (TransactionCommitted $event) use (&$attempts, $other): void {
        if ($event->connectionName === DB::getDefaultConnection() && ++$attempts === 1) {
            $other();
        }
    });

    // No unique-key error, no failed attempt: this run sees that the import moved on, and ends.
    expect(($this->run)())->toBe(ImportProcessor::DONE)
        ->and($attempts)->toBeGreaterThanOrEqual(1)
        ->and(array_keys(rowsOf($this->import)))->toBe([2, 3])
        ->and(importOf($this->owner, $this->import)->status->value)->toBe('running');

    // The next run goes on from where the other attempt stopped.
    expect(($this->run)())->toBe(ImportProcessor::DONE)
        ->and(array_keys(rowsOf($this->import)))->toBe([2, 3, 4])
        ->and(importOf($this->owner, $this->import)->status->value)->toBe('parsed');
});

it('writes nothing when the place in the file moved since the claim, even if the rows look the same', function () {
    $moved = false;

    // Only the place is moved, on the other connection: the highest line alone would not show it.
    Event::listen(TransactionCommitted::class, function (TransactionCommitted $event) use (&$moved): void {
        if ($event->connectionName === DB::getDefaultConnection() && ! $moved) {
            $moved = true;
            enterWorkspace($this->other, $this->workspace);
            $this->other->update('update imports set resume_offset = ?, resume_line = 2 where id = ?', [strlen("comment\none\n"), $this->import]);
        }
    });

    // A run that paired its old place with the rows as they are would write line 2 again from the start.
    expect(($this->run)())->toBe(ImportProcessor::DONE)
        ->and($moved)->toBeTrue()
        ->and(rowsOf($this->import))->toBe([])
        ->and(importOf($this->owner, $this->import)->status->value)->toBe('running');
});

it('takes the workspace, the source and the import in that order, in every transaction of the worker and in a deletion', function () {
    config(['imports.batch_rows' => 2]);

    ($this->run)();

    // Marking it as running, two batches: three transactions, the same three locks each time.
    expect(array_keys(rowsOf($this->import)))->toBe([2, 3, 4])
        ->and($this->locks)->toBe(array_merge(...array_fill(0, 3, ['workspaces', 'sources', 'imports'])));

    $this->locks = [];
    call($this->owner->token, 'DELETE', "api/v1/workspaces/{$this->workspace}/sources/{$this->source->id}")->assertNoContent();

    expect($this->locks)->toBe(['workspaces', 'sources', 'imports'])
        ->and(everywhere('imports')->count())->toBe(0);
});

it('makes the import worker wait for retention before deciding whether a row is a duplicate', function () {
    $w = $this->owner->workspace;
    $key = (new DedupKeys($w->id, $this->source->id))->for(new MappedRow(2, null, 'one'));
    commentIn($w, $this->source, 'one', attributes: ['dedup_key' => $key, 'commented_at' => '2000-01-01']);
    enterWorkspace($this->other, $w->id);
    app(WorkspaceContext::class)->run($w->id, function () use ($w) {
        $w->update(['retention_months' => 1]);
        $this->other->transaction(function () use ($w) {
            DB::usingConnection('second', fn () => (new RetainCommentsJob($w->id))->handle());
            expect($this->locks)->toBe(['workspaces', 'sources', 'imports']);
            $this->locks = [];
            expect($this->run)->toThrow(QueryException::class, '55P03')
                ->and($this->locks)->toBe([]);
        });
    });
    expect(($this->run)())->toBe(ImportProcessor::DONE)
        ->and(rowsOf($this->import)[2])->toBe(['pending', null])
        ->and(everywhere('comments')->count())->toBe(0);
});
