<?php

use App\Providers\AppServiceProvider;
use App\Support\DatabaseRole;
use App\Support\WorkspaceContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/*
 * The check made whenever the application's connection opens: the role must be one that
 * row-level security binds. Nothing here is rolled back, so nothing here writes a row.
 */

final class AsksForTheOwningRole implements ShouldQueue
{
    use Dispatchable;

    public function handle(): void
    {
        DB::connection('migration')->select('select 1');
    }
}

beforeEach(function () {
    $this->artisan('migrate', ['--database' => 'migration'])->assertSuccessful();
});

it('names what is wrong with a role', function (array $facts, ?string $problem) {
    $found = DatabaseRole::problem(...$facts);

    $problem === null ? expect($found)->toBeNull() : expect($found)->toContain($problem);
})->with([
    'a plain role' => [[false, false, false, false], null],
    'a superuser' => [[true, false, false, false], 'is a superuser'],
    'a role with BYPASSRLS' => [[false, true, false, false], 'has BYPASSRLS'],
    'a member of such a role' => [[false, false, true, false], 'is a member of a superuser or BYPASSRLS role'],
    'the owner of a workspace table' => [[false, false, false, true], 'owns a workspace table'],
    'a superuser that also owns' => [[true, false, false, true], 'is a superuser'],
    'a role that may replicate' => [[false, false, false, false, true], 'may replicate'],
]);

it('accepts the application role and refuses the role that owns the tables', function () {
    DatabaseRole::assertSafe(DB::connection()->getPdo());

    expect(fn () => DatabaseRole::assertSafe(asOwner()->getPdo()))
        ->toThrow(RuntimeException::class, 'owns a workspace table');
});

it('starts a session with no workspace, whatever default its role carries', function () {
    // A role the check script made: a member of the application role whose own default names workspace 1.
    $defaulted = env('DB_DEFAULTED_USERNAME');
    expect($defaulted)->toBeString()->not->toBe('');

    config(['database.connections.raw' => ['username' => $defaulted] + config('database.connections.pgsql')]);
    expect(DB::connection('raw')->scalar("select current_setting('app.workspace_id', true)"))->toBe('1');
    DB::disconnect('raw');

    config(['database.connections.pgsql.username' => $defaulted]);
    DB::purge('pgsql');

    // The same role through the application's connection: the default is gone before the first statement.
    expect(DB::scalar('select current_user'))->toBe($defaulted)
        ->and(DB::scalar("select current_setting('app.workspace_id', true)"))->toBe('');

    DB::reconnect();
    expect(DB::scalar("select current_setting('app.workspace_id', true)"))->toBe('');
});

it('keeps the connection of the owning role to the migrate commands', function () {
    $refused = 'is for `php artisan migrate --database=migration` only';

    // The migration in beforeEach used it; it is not left open for what runs next.
    expect(DB::getConnections())->not->toHaveKey('migration')
        ->and(fn () => DB::connection('migration'))->toThrow(RuntimeException::class, $refused)
        ->and(fn () => DB::connection('migration')->select('select 1'))->toThrow(RuntimeException::class, $refused)
        ->and(DB::getConnections())->not->toHaveKey('migration');

    // In a request.
    Route::get('/owning-role', fn () => DB::connection('migration')->scalar('select current_user'));
    $this->get('/owning-role')->assertStatus(500)->assertExactJson(['message' => 'Server Error']);

    // In a console command that is not a migration, and in a job.
    Artisan::command('owning:role', fn () => $this->line(DB::connection('migration')->scalar('select current_user')));
    // The console application was built for the migration above; it is built again with the new command.
    app(Kernel::class)->setArtisan(null);
    expect(fn () => $this->artisan('owning:role')->run())->toThrow(RuntimeException::class, $refused)
        ->and(fn () => AsksForTheOwningRole::dispatch())->toThrow(RuntimeException::class, $refused);

    // A migrate command still gets it.
    $this->artisan('migrate:status', ['--database' => 'migration'])->assertSuccessful();
    expect(DB::getConnections())->not->toHaveKey('migration');
});

it('refuses to start when a setting points the cache, the session or the queue at the owning role', function (string $setting) {
    config([$setting => 'migration']);

    expect(fn () => (new AppServiceProvider($this->app))->register())
        ->toThrow(RuntimeException::class, 'names the database connection [migration], which is for the migrations only');
})->with([
    'DB_CACHE_CONNECTION' => ['cache.stores.database.connection'],
    'DB_CACHE_LOCK_CONNECTION' => ['cache.stores.database.lock_connection'],
    'SESSION_CONNECTION' => ['session.connection'],
    'the queue' => ['queue.connections.database.connection'],
    'DB_CONNECTION' => ['database.default'],
]);

it('starts with the settings as they are', function () {
    (new AppServiceProvider($this->app))->register();

    expect(config('cache.stores.database.connection'))->toBeNull();
});

it('refuses to serve on a connection of the owning role, and says so on /readyz', function () {
    config([
        'database.connections.pgsql.username' => config('database.connections.migration.username'),
        'database.connections.pgsql.password' => config('database.connections.migration.password'),
    ]);
    DB::purge('pgsql');

    // Nothing is asked of the database until a statement is, so the process still answers.
    $this->get('/healthz')->assertOk();

    // Refused at the first statement, and again at the next: no session of that role is kept.
    expect(fn () => DB::select('select 1'))->toThrow(RuntimeException::class, 'owns a workspace table')
        ->and(fn () => DB::select('select 1'))->toThrow(RuntimeException::class, 'owns a workspace table')
        ->and(DB::connection()->getRawPdo())->toBeInstanceOf(Closure::class);

    $this->get('/readyz')->assertStatus(503)->assertExactJson(['status' => 'unavailable']);
    $this->postJson('/api/v1/login', ['email' => 'ada@example.test', 'password' => 'a-long-enough-password'])
        ->assertStatus(500)->assertExactJson(['message' => 'Server Error']);
});

it('binds the owning role too: with no workspace set it reads no row', function () {
    expect(asOwner()->scalar('select count(*) from memberships'))->toBe(0)
        ->and(asOwner()->scalar('select count(*) from workspaces'))->toBe(0)
        ->and(asOwner()->scalar("select relforcerowsecurity from pg_class where oid = 'memberships'::regclass"))->toBeTrue();
});

it('refuses the owning role under every name its connection can be asked for by', function (string $name) {
    $refused = 'is for `php artisan migrate --database=migration` only';

    // The first time and the second: a refused connection is not left behind under the name that was asked for.
    expect(fn () => DB::connection($name)->select('select 1'))->toThrow(RuntimeException::class, $refused)
        ->and(array_keys(DB::getConnections()))->not->toContain($name)
        ->and(fn () => DB::connection($name)->select('select 1'))->toThrow(RuntimeException::class, $refused)
        ->and(array_keys(DB::getConnections()))->not->toContain($name, 'migration');
})->with(['migration::read', 'migration::write', 'migration::direct']);

it('refuses to start when a setting names the owning role with a suffix', function (string $setting) {
    config([$setting => 'migration::read']);

    expect(fn () => (new AppServiceProvider($this->app))->register())
        ->toThrow(RuntimeException::class, 'names the database connection [migration], which is for the migrations only');
})->with(['cache.stores.database.connection', 'session.connection', 'queue.connections.database.connection', 'database.default']);

it('starts every session of the application connection with no workspace and keeps each in step with the context', function (string $name) {
    // The role whose own default names workspace 1, so a session that was left alone would show it.
    config(['database.connections.pgsql.username' => env('DB_DEFAULTED_USERNAME')]);
    DB::purge('pgsql');

    $context = app(WorkspaceContext::class);
    $setting = fn (?string $connection): ?string => DB::connection($connection)->scalar("select current_setting('app.workspace_id', true)");

    expect($setting($name))->toBe('');

    $context->set(7);
    expect($setting($name))->toBe('7')->and($setting(null))->toBe('7');

    expect($context->run(9, fn (): array => [$setting($name), $setting(null)]))->toBe(['9', '9'])
        ->and($setting($name))->toBe('7');

    $context->clear();
    expect($setting($name))->toBe('')->and($setting(null))->toBe('');

    DB::purge($name);
})->with(['pgsql::direct', 'pgsql::read', 'pgsql::write']);

it('keeps the context as it was when the session cannot be given the new workspace', function () {
    $context = app(WorkspaceContext::class);
    $session = DB::connection()->getPdo();

    $inside = $context->run(5, function () use ($context, $session): array {
        // The session is put where it takes no statement, without the framework knowing of a transaction.
        $session->exec('begin');
        try {
            $session->exec('select 1 / 0');
        } catch (PDOException) {
        }

        $ran = false;
        $refused = null;
        try {
            $context->run(6, function () use (&$ran): void {
                $ran = true;
            });
        } catch (PDOException $e) {
            $refused = $e->getCode();
        }

        $during = $context->id();
        $session->exec('rollback');

        return [$ran, $refused, $during, DB::scalar("select current_setting('app.workspace_id', true)")];
    });

    expect($inside)->toBe([false, '25P02', 5, '5'])
        ->and($context->id())->toBeNull();
});

it('refuses to run the tests when the migrations would land in another database than the one the tests use', function () {
    $migration = config('database.connections.migration');
    config(['database.connections.migration.database' => 'postgres']);

    try {
        expect(fn () => TestCase::assertOneTestDatabase($this->app))
            ->toThrow(RuntimeException::class, 'which is not the same database');
    } finally {
        config(['database.connections.migration' => $migration]);
    }

    // With the settings as they are it passes, and the tests' own connection is the right one again.
    TestCase::assertOneTestDatabase($this->app);
    expect(asOwner()->scalar('select current_database()'))->toBe(DB::scalar('select current_database()'));
});

it('does not keep a connection that failed the role check, under whatever name it was asked for', function (string $name) {
    config([
        'database.connections.pgsql.username' => config('database.connections.migration.username'),
        'database.connections.pgsql.password' => config('database.connections.migration.password'),
    ]);
    DB::purge('pgsql');

    // A suffixed name opens its session at once, and the manager keeps the connection before anyone can check it.
    expect(fn () => DB::connection($name)->select('select 1'))->toThrow(RuntimeException::class, 'owns a workspace table')
        ->and(array_keys(DB::getConnections()))->not->toContain($name)
        ->and(fn () => DB::connection($name)->select('select 1'))->toThrow(RuntimeException::class, 'owns a workspace table')
        ->and(array_keys(DB::getConnections()))->not->toContain($name);
})->with(['pgsql::write', 'pgsql::read', 'pgsql::direct']);

it('finds the role attributes the check reads, on the roles the tests run as', function () {
    $attributes = fn (string $role): array => (array) asOwner()->selectOne('select rolsuper, rolbypassrls, rolreplication, rolcreatedb, rolcreaterole from pg_roles where rolname = ?', [$role]);
    $none = ['rolsuper' => false, 'rolbypassrls' => false, 'rolreplication' => false, 'rolcreatedb' => false, 'rolcreaterole' => false];

    expect($attributes(config('database.connections.pgsql.username')))->toBe($none)
        ->and($attributes(config('database.connections.migration.username')))->toBe($none);
});
