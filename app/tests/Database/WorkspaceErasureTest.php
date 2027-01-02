<?php

use App\Jobs\EmbedWorkspaceJob;
use App\Jobs\MaskImportJob;
use App\Jobs\SentimentWorkspaceJob;
use App\Support\WorkspaceContext;
use Database\Factories\UserFactory;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../Support/workspaceRows.php';

beforeEach(function () {
    $this->artisan('migrate', ['--database' => 'migration'])->assertSuccessful();
    Storage::fake('uploads');
    $this->erased = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) {
        if ($event->message === 'workspace.erased') {
            $this->erased[] = [$event->level, $event->context];
        }
    });
});

afterEach(function () {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    asOwner()->statement('truncate users, workspaces, models, jobs, failed_jobs, retrieval_searches, cache, cache_locks restart identity cascade');
});

function eraseTables(): array
{
    return asOwner()->select(<<<'SQL'
        with recursive scoped as (
            select attrelid, attnum from pg_attribute where attname = 'workspace_id' and not attisdropped
        ), cascade_tables(oid) as (
            select 'workspaces'::regclass::oid
            union
            select f.conrelid from pg_constraint f join cascade_tables parent on f.confrelid = parent.oid
            left join scoped s on s.attrelid = f.conrelid
            where f.contype = 'f' and f.confdeltype = 'c'
              and (s.attnum is null or (parent.oid = 'workspaces'::regclass and f.conkey = array[s.attnum]))
              and not exists (
                  select from pg_attribute a where a.attrelid = f.conrelid and a.attnum = any(f.conkey) and not a.attnotnull
              )
        )
        select c.oid::regclass::text as name, c.relforcerowsecurity as forced,
            c.oid in (select oid from cascade_tables) as cascades,
            exists (select from scoped where attrelid = c.oid) as scoped
        from pg_class c
        join pg_namespace n on n.oid = c.relnamespace
        -- Every schema, and a materialised view too: it keeps what it has read.
        where c.relkind in ('r', 'p', 'm', 'f') and n.nspname !~ '^pg_' and n.nspname <> 'information_schema'
        order by name
        SQL);
}

function uncoveredTables(): array
{
    $exceptions = [
        'users' => 'Accounts survive.',
        'models' => 'All workspaces share the registry.',
        'migrations' => 'The schema belongs to the installation.',
        'public_checkpoints.checkpoint_migrations' => 'The checkpoint format is shared.',
        'cache' => 'The placeholder hash is shared.',
        'cache_locks' => 'The queue releases its unique locks explicitly.',
        'rate_limits' => 'Only keyed hashes, counts and expiry times.',
        'jobs' => 'The workspace id is in the payload.',
        'failed_jobs' => 'The trigger deletes by job_workspace_id.',
        'retrieval_searches' => 'The trigger deletes by text scope.',
    ];
    $tables = eraseTables();
    expect(count($tables))->toBeGreaterThan(30);

    return array_column(array_filter($tables, fn ($table) => ! $table->cascades
        && ($table->scoped || ! isset($exceptions[$table->name]))), 'name');
}

it('refuses a table whose rows can survive the workspace', function (string $name, string $statement) {
    $owner = asOwner();
    $owner->beginTransaction();
    try {
        $owner->statement("create {$statement}");
        expect(uncoveredTables())->toBe([$name]);
    } finally {
        $owner->rollBack();
    }
})->with([
    'plain workspace' => ['uncovered', 'table uncovered (workspace_id bigint not null)'],
    'optional theme' => ['uncovered', 'table uncovered (workspace_id bigint not null, theme_id bigint references themes(id) on delete cascade)'],
    'required theme' => ['uncovered', 'table uncovered (workspace_id bigint not null, theme_id bigint not null references themes(id) on delete cascade)'],
    'unknown table' => ['uncovered', 'table uncovered (id bigint)'],
    'unknown checkpoint' => ['public_checkpoints.uncovered', 'table public_checkpoints.uncovered (run_id bigint not null)'],
    'optional path' => ['uncovered', 'table uncovered (theme_id bigint references themes(id) on delete cascade)'],
    'unknown schema' => ['elsewhere.uncovered', 'schema elsewhere create table uncovered (id bigint)'],
    'materialised view' => ['uncovered', 'materialized view uncovered as select id from themes'],
]);

it('classifies every table and indexes the referencing columns of each cascade', function () {
    expect(uncoveredTables())->toBe([]);
    $missing = asOwner()->select(<<<'SQL'
        select conrelid::regclass::text as child, conname
        from pg_constraint f
        where contype = 'f' and confdeltype = 'c'
          and connamespace in (current_schema()::regnamespace, 'public_checkpoints'::regnamespace)
          and not exists (
              select from pg_index i where i.indrelid = f.conrelid and i.indisvalid
              and (i.indpred is null or exists (
                  select from pg_attribute a where a.attrelid = i.indrelid and a.attnum = any(f.conkey)
                  and pg_get_expr(i.indpred, i.indrelid) = format('(%I IS NOT NULL)', a.attname)
              ))
              and i.indnkeyatts >= cardinality(f.conkey)
              and i.indkey[0 : cardinality(f.conkey) - 1] = f.conkey
          )
        SQL);
    expect($missing)->toBe([]);
});

function eraseSnapshot(): array
{
    $owner = asOwner();
    $owner->beginTransaction();
    try {
        $all = [];
        foreach (eraseTables() as $table) {
            $name = $table->name;
            if ($table->forced) {
                $owner->statement("alter table {$name} no force row level security");
            }
            $all[$name] = array_column($owner->select("select to_jsonb(t)::text as row from {$name} t order by 1"), 'row');
        }

        return $all;
    } finally {
        $owner->rollBack();
    }
}

function fillForErase(int $model): object
{
    $person = actor();
    $id = $person->workspace->id;
    inviteTo($person->workspace, "guest{$id}@example.test");
    app(WorkspaceContext::class)->run($id, function () use ($id, $person, $model) {
        plantRows($id, $person->user->id, $model);
        $run = DB::table('agent_runs')->sole()->id;
        asOwner()->insert("insert into public_checkpoints.checkpoints (thread_id, checkpoint_id, checkpoint) values (?, 'a', '{}')", [$run]);
        asOwner()->insert("insert into public_checkpoints.checkpoint_blobs (thread_id, channel, version, type) values (?, 'a', 'b', 'json')", [$run]);
        asOwner()->insert("insert into public_checkpoints.checkpoint_writes (thread_id, checkpoint_id, task_id, idx, channel, blob) values (?, 'a', 'b', 1, 'run', '{}')", [$run]);
        EmbedWorkspaceJob::dispatch($id);
        SentimentWorkspaceJob::dispatch($id);
        MaskImportJob::dispatch($id, DB::table('imports')->sole()->id);
        DB::table('failed_jobs')->insert(['job_class' => MaskImportJob::class, 'job_workspace_id' => $id,
            'attempts' => 3, 'exception_class' => RuntimeException::class, 'failed_at' => now()]);
    });
    $removed = sourceIn($person->workspace, 'Older source');
    $import = upload($person, $removed, "comment\nA late parcel\n")->assertCreated()->json('data.id');
    app(WorkspaceContext::class)->run($id, function () use ($id, $import) {
        MaskImportJob::dispatch($id, $import);
    });
    call($person->token, 'DELETE', "api/v1/workspaces/{$id}/sources/{$removed->id}")->assertNoContent();
    call($person->token, 'GET', "api/v1/workspaces/{$id}/comments?q=late")->assertOk();

    return $person;
}

it('erases only the selected rows across both schemas as the application role', function () {
    config(['cache.default' => 'database', 'queue.default' => 'database']);
    withMasking();
    $model = DB::table('models')->insertGetId(['task' => 'embed', 'name' => 'example', 'revision' => 'r1', 'file_hash' => str_repeat('c', 64)]);
    $other = fillForErase($model);
    call(null, 'POST', 'api/v1/login', ['email' => $other->user->email, 'password' => 'wrong'])->assertUnauthorized();
    $kept = eraseSnapshot();
    expect($kept['cache_locks'])->toHaveCount(4);
    config(['trustedproxy.proxies' => ['127.0.0.1']]);
    $this->withHeader('X-Forwarded-For', '203.0.113.1');
    $person = fillForErase($model);
    $id = $person->workspace->id;
    $before = eraseSnapshot();
    foreach ($before as $name => $rows) {
        if (! in_array($name, ['migrations', 'models', 'users', 'public_checkpoints.checkpoint_migrations', 'cache', 'rate_limits'], true)) {
            expect(count($kept[$name]))->toBeGreaterThan(0, $name)
                ->and(count($rows))->toBeGreaterThan(count($kept[$name]), $name);
        }
    }
    expect(DB::scalar('select current_user'))->toBe(config('database.connections.pgsql.username'));
    expect(DB::scalar("select has_function_privilege('forget_workspace_records()', 'execute')"))->toBeFalse();
    foreach (['audit_log', 'retrieval_searches'] as $table) {
        expect(fn () => DB::table($table)->delete())->toThrow(QueryException::class, '42501');
    }
    foreach (['checkpoints', 'checkpoint_blobs', 'checkpoint_writes'] as $table) {
        expect(fn () => DB::table("public_checkpoints.{$table}")->get())->toThrow(QueryException::class, '42501');
    }

    call($person->token, 'DELETE', "api/v1/workspaces/{$id}", ['name' => $person->workspace->name, 'password' => UserFactory::PASSWORD])->assertNoContent();
    $after = eraseSnapshot();
    $kept['users'] = $before['users'];
    foreach ($after as $name => $rows) {
        if ($name === 'rate_limits') {
            expect($kept[$name])->not->toBeEmpty()
                ->and(array_diff($kept[$name], $rows))->toBe([]);
            foreach ($rows as $row) {
                expect(json_decode($row, true)['key'])->toMatch('/^[a-f0-9]{64}$/');
            }

            continue;
        }
        expect($rows === $kept[$name])->toBeTrue("Unexpected rows in {$name}");
    }
    call($other->token, 'GET', 'api/v1/me')->assertOk();
});

it('removes the whole upload folder and records only ids once the transaction commits', function () {
    $person = actor();
    $id = $person->workspace->id;
    $other = actor();
    $otherId = $other->workspace->id;
    $disk = Storage::disk('uploads');
    upload($person, sourceIn($person->workspace), "comment\ntest\n")->assertCreated();
    $disk->put("{$id}/unlisted", 'orphan');
    $disk->put("{$otherId}/unlisted", 'keep');
    $erase = fn () => call($person->token, 'DELETE', "api/v1/workspaces/{$id}", ['name' => $person->workspace->name, 'password' => UserFactory::PASSWORD])->assertNoContent();
    DB::beginTransaction();
    $erase();
    expect($disk->allFiles((string) $id))->toHaveCount(2)->and($this->erased)->toBe([]);
    DB::rollBack();
    expect($disk->allFiles((string) $id))->toHaveCount(2)->and($this->erased)->toBe([]);
    $erase();
    expect($disk->directories())->toBe([(string) $otherId])
        ->and($this->erased)->toBe([['notice', ['workspace_id' => $id, 'user_id' => $person->user->id]]]);

    $upload = str_repeat('b', 40);
    $disk->put("{$id}/left/behind", 'keep');
    $disk->put("{$id}/{$upload}", 'retry');
    $disk->put("{$id}/other", 'keep');
    $disk->put("{$otherId}/{$upload}", 'keep');
    $this->artisan('workspaces:sweep')->assertSuccessful();
    expect($disk->allFiles((string) $id))->toBe(["{$id}/left/behind", "{$id}/other"])
        ->and($disk->exists("{$otherId}/{$upload}"))->toBeTrue();
});

it('forgets only the search and failure records of the deleted workspaces, whatever workspace is set', function (bool $set) {
    $other = actor()->workspace->id;
    $id = actor()->workspace->id;
    $also = actor()->workspace->id;
    $owner = asOwner();
    $owner->beginTransaction();
    try {
        $owner->statement('alter table workspaces no force row level security');
        $owner->statement('alter table retrieval_searches no force row level security');
        foreach ([['comments', 'workspace_id', $id], ['comments', 'workspace_id', $also], ['comments', 'workspace_id', $other], ['articles', 'workspace_id', $id], ['comments', 'source_id', $id]] as $record) {
            $owner->insert(<<<'SQL'
                insert into retrieval_searches (id, searched_at, corpus, mode, ranking_version, scope_column, scope_value,
                    scope, result_limit, results, result_count, floor_refused, duration_us)
                values (gen_random_uuid(), now(), ?, 'keyword', 'keyword-en-v1', ?, ?, '{}', 10, '[]', 0, false, 1)
                SQL, $record);
        }
        foreach ([$id, $also, $other, null] as $workspace) {
            $owner->insert('insert into failed_jobs (job_class, job_workspace_id, attempts, exception_class, failed_at) values (?, ?, 3, ?, now())',
                [EmbedWorkspaceJob::class, $workspace, RuntimeException::class]);
        }
        $owner->statement('alter table retrieval_searches force row level security');
        $owner->select("select set_config('app.workspace_id', ?, true)", [$set ? (string) $other : '']);
        expect($owner->delete('delete from workspaces where id in (?, ?)', [$id, $also]))->toBe(2)
            ->and($owner->scalar("select current_setting('app.workspace_id', true)"))->toBe($set ? (string) $other : '');
        $owner->statement('alter table retrieval_searches no force row level security');
        expect($owner->select('select corpus, scope_column, scope_value from retrieval_searches order by 1, 2, 3'))->toEqual([
            (object) ['corpus' => 'articles', 'scope_column' => 'workspace_id', 'scope_value' => (string) $id],
            (object) ['corpus' => 'comments', 'scope_column' => 'source_id', 'scope_value' => (string) $id],
            (object) ['corpus' => 'comments', 'scope_column' => 'workspace_id', 'scope_value' => (string) $other],
        ])->and(array_column($owner->select('select job_workspace_id from failed_jobs order by id'), 'job_workspace_id'))->toBe([$other, null])
            ->and($owner->scalar(<<<'SQL'
                select prosecdef and 'search_path=pg_catalog, pg_temp' = any(proconfig)
                    and not exists (select from aclexplode(proacl) where grantee = 0)
                from pg_proc where oid = 'forget_workspace_records()'::regprocedure
                SQL))->toBeTrue();
    } finally {
        $owner->rollBack();
    }
})->with(['none' => [false], 'another' => [true]]);

it('repeats an erase as the administrator after restoring a dump', function () {
    config(['cache.default' => 'database', 'queue.default' => 'database']);
    withMasking();
    $model = DB::table('models')->insertGetId(['task' => 'embed', 'name' => 'example', 'revision' => 'r1', 'file_hash' => str_repeat('c', 64)]);
    $other = fillForErase($model);
    DB::table('jobs')->update(['queue' => 'other']);
    $disk = Storage::disk('uploads');
    $file = '/'.str_repeat('a', 40);
    $disk->put($other->workspace->id.$file, 'keep');
    $kept = eraseSnapshot();
    $id = fillForErase($model)->workspace->id;
    $disk->put($id.$file, 'remove');
    $before = eraseSnapshot();
    $owner = asOwner();
    $owner->transaction(function () use ($owner, $id) {
        $owner->statement('alter table workspaces no force row level security');
        expect($owner->delete('delete from workspaces where id in (?, ?)', [$id, $id + 1]))->toBe(1);
        $owner->statement('alter table workspaces force row level security');
    });
    $this->artisan('workspaces:sweep')->assertSuccessful();
    expect(workUntilEmpty())->toBe(0);
    $after = eraseSnapshot();
    foreach (['users', 'rate_limits'] as $shared) {
        $kept[$shared] = $before[$shared];
    }
    foreach ($after as $table => $rows) {
        expect($rows === $kept[$table])->toBeTrue("Unexpected rows in {$table}");
    }
    expect($disk->allFiles())->toBe([$other->workspace->id.$file]);
});

it('reports a failed folder removal once and retries on the schedule', function (bool $throws) {
    $owner = actor();
    $id = $owner->workspace->id;
    $disk = Storage::disk('uploads');
    $disk->put($id.'/'.str_repeat('a', 40), 'retry');
    $broken = $this->createMock(Filesystem::class);
    $delete = $broken->expects($this->once())->method('deleteDirectory')->with((string) $id);
    if ($throws) {
        $delete->willThrowException(new LogicException('private path'));
    } else {
        $delete->willReturn(false);
    }
    Storage::set('uploads', $broken);
    $errors = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$errors) {
        if ($event->level === 'error') {
            $errors[] = [$event->message, $event->context];
        }
    });
    call($owner->token, 'DELETE', "api/v1/workspaces/{$id}", [
        'name' => $owner->workspace->name, 'password' => UserFactory::PASSWORD,
    ])->assertNoContent();
    Storage::set('uploads', $disk);
    expect($errors)->toBe([['workspace.uploads_failed', ['workspace_id' => $id, 'exception' => $throws ? LogicException::class : RuntimeException::class]]])
        ->and($disk->allFiles())->toHaveCount(1);

    $event = collect(app(Schedule::class)->events())->sole(fn ($event) => str_contains((string) $event->command, 'workspaces:sweep'));
    expect($event->expression)->toBe('*/10 * * * *')->and($event->withoutOverlapping)->toBeTrue();
    $this->artisan('workspaces:sweep')->assertSuccessful();
    expect($disk->directories())->toBe([]);
})->with([true, false]);

it('counts an upload the sweep could not delete', function () {
    $gone = actor()->workspace->id + 1;
    $disk = $this->createMock(Filesystem::class);
    $file = $gone.'/'.str_repeat('c', 40);
    $disk->expects($this->once())->method('directories')->willReturn([(string) $gone]);
    $disk->expects($this->once())->method('files')->with((string) $gone)->willReturn([$file]);
    $disk->expects($this->once())->method('delete')->with($file)->willReturn(false);
    Storage::set('uploads', $disk);
    $this->artisan('workspaces:sweep')
        ->expectsOutput('uploads deleted: 0')
        ->expectsOutput('could not be dealt with: 1')->assertFailed();
});
