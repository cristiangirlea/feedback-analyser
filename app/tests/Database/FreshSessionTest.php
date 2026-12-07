<?php

use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * A session on which the setting was never written at all, which is what a new connection is.
 * The rows are committed, so a second connection can look for them.
 */

beforeEach(function () {
    $this->artisan('migrate', ['--database' => 'migration'])->assertSuccessful();

    $this->owner = actor();
    $this->workspace = $this->owner->workspace->id;

    config(['database.connections.fresh' => config('database.connections.pgsql')]);
    $this->fresh = DB::connection('fresh');
});

afterEach(function () {
    DB::disconnect('fresh');
    asOwner()->statement('truncate table users, workspaces restart identity cascade');
});

it('shows no row and takes no write on a session that never had the setting', function () {
    expect($this->fresh->scalar("select current_setting('app.workspace_id', true)"))->toBeNull();

    foreach (['workspaces', 'memberships', 'api_tokens'] as $table) {
        expect($this->fresh->scalar("select count(*) from {$table}"))->toBe(0, $table);
    }

    expect($this->fresh->update('update memberships set role = ?', ['viewer']))->toBe(0)
        ->and($this->fresh->delete('delete from api_tokens'))->toBe(0)
        ->and(fn () => $this->fresh->insert('insert into memberships (workspace_id, user_id, role) values (?, ?, ?)', [$this->workspace, $this->owner->user->id, 'viewer']))
        ->toThrow(QueryException::class, 'row-level security policy');

    // The rows are there, for a session that names their workspace.
    enterWorkspace($this->fresh, $this->workspace);
    expect($this->fresh->scalar('select count(*) from memberships'))->toBe(1)
        ->and($this->fresh->scalar('select role from memberships'))->toBe('owner');
});

it('sets the workspace and checks the role in a process of its own, where the connection exists before the application has started', function () {
    $run = function (array $environment): array {
        $process = proc_open([PHP_BINARY, 'artisan', 'workspace:probe', '--workspace='.$this->workspace], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $environment + getenv());
        $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);

        return [proc_close($process), $output];
    };

    [$status, $output] = $run(['QUEUE_CONNECTION' => 'sync']);
    expect($output)->toContain("command: workspace={$this->workspace} members=1")->and($status)->toBe(0);

    // The same command as the role that owns the tables is refused before it reads anything.
    [$status, $output] = $run([
        'QUEUE_CONNECTION' => 'sync',
        'LOG_CHANNEL' => 'stderr',
        'DB_USERNAME' => config('database.connections.migration.username'),
        'DB_PASSWORD' => config('database.connections.migration.password'),
    ]);
    expect($status)->not->toBe(0)
        ->and($output)->toContain('owns a workspace table')->not->toContain('members=');
});

it('gives a connection that is opened again the workspace of the context, and none when there is none', function () {
    $context = app(WorkspaceContext::class);
    $setting = fn (): ?string => DB::scalar("select current_setting('app.workspace_id', true)");
    $backend = fn (): int => DB::scalar('select pg_backend_pid()');

    $context->set($this->workspace);
    $first = $backend();
    DB::reconnect();

    expect($backend())->not->toBe($first)
        ->and($setting())->toBe((string) $this->workspace)
        ->and(DB::scalar('select count(*) from memberships'))->toBe(1);

    $context->clear();
    DB::reconnect();

    // Written empty when the session opens, never left to a default.
    expect($setting())->toBe('')
        ->and(DB::scalar('select count(*) from memberships'))->toBe(0);
});

it('settles each connection on its own: one that is in step cannot answer for one that is not', function () {
    $context = app(WorkspaceContext::class);
    $setting = fn (?string $name): ?string => DB::connection($name)->scalar("select current_setting('app.workspace_id', true)");

    // The connection under its own name and under another, both open, both in the workspace.
    $context->set($this->workspace);
    expect([$setting(null), $setting('pgsql::write')])->toBe(array_fill(0, 2, (string) $this->workspace));

    // A transaction fails on the first. Leaving the workspace cannot be written there, and can on the second.
    DB::beginTransaction();
    try {
        DB::statement('select 1 / 0');
    } catch (QueryException) {
    }
    $context->clear();
    expect($setting('pgsql::write'))->toBe('');

    // The failed transaction is ended with a commit, which the server turns into a rollback.
    DB::commit();

    expect($setting(null))->toBe('')
        ->and(DB::scalar('select count(*) from memberships'))->toBe(0);

    DB::purge('pgsql::write');
});
