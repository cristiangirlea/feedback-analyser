<?php

namespace Tests;

use App\Jobs\MaskImportJob;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Foundation\Application as ApplicationContract;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    // The owning role under a name of the tests' own: the application's `migration` connection answers to the migrate commands only.
    public const string OWNER_CONNECTION = 'test_owner';

    // Switched on for one query by workspaceIds(), and read by a policy that exists in a test database only.
    private const string LISTING_SETTING = 'app.test_list_workspaces';

    protected function tearDown(): void
    {
        parent::tearDown();

        // Each test leaves its application in reference cycles; collected here, the suite stays within PHP's default memory limit.
        gc_collect_cycles();
    }

    protected function setUp(): void
    {
        parent::setUp();

        // The test before and its application, replaced just now, sit in reference cycles; PHP alone
        // frees them only after hundreds of tests, which lets the suite outgrow the default memory limit.
        gc_collect_cycles();

        // An import's masking waits for a test that asks for it (withMasking()); the others see their imports stay parsed.
        Bus::fake([MaskImportJob::class]);

        // After every migration a test runs, and now, for the one the set-up above may have run.
        Event::listen(CommandFinished::class, function (CommandFinished $event): void {
            if (str_starts_with((string) $event->command, 'migrate')) {
                self::letTestsListWorkspaces();
            }
        });
        self::letTestsListWorkspaces();
    }

    /**
     * The id of every workspace there is, however it was made: with the model, with bare SQL,
     * with an id of its own. The application role sees one workspace at a time, so the list is
     * read through a policy made for the tests, which shows the ids while a test-only setting
     * is on and at no other time.
     *
     * @return list<int>
     */
    public static function workspaceIds(): array
    {
        DB::select('select set_config(?, ?, false)', [self::LISTING_SETTING, 'on']);

        try {
            return array_column(DB::select('select id from workspaces order by id'), 'id');
        } finally {
            DB::select('select set_config(?, ?, false)', [self::LISTING_SETTING, 'off']);
        }
    }

    // Made by the owning role, once per migrated schema, before the test has touched a table.
    private static function letTestsListWorkspaces(): void
    {
        $owner = DB::connection(self::OWNER_CONNECTION);
        $role = '"'.config('database.connections.pgsql.username').'"';

        try {
            if ($owner->scalar("select count(*) from pg_policies where schemaname = current_schema() and tablename = 'workspaces' and policyname = 'test_list_workspaces'") === 0) {
                $owner->statement("create policy test_list_workspaces on workspaces for select to {$role} using (current_setting('".self::LISTING_SETTING."', true) = 'on')");
            }
        } catch (QueryException) {
            // Before the first migration there is no table, and no workspace to list.
        }
    }

    public function createApplication(): Application
    {
        $app = require Application::inferBasePath().'/bootstrap/app.php';

        self::readNoSettingsFile($app);

        // As the artisan binary does: a command run by a test announces its start and its end,
        // which is what lets a migrate command, and no other, use the owning role's connection.
        $app->make(Kernel::class)->rerouteSymfonyCommandEvents();

        $app->make(Kernel::class)->bootstrap();

        // The suite drops every table, so before any set-up the server itself is asked where this is.
        self::assertOneTestDatabase($app);

        return $app;
    }

    // What the server says it is connected to; a configured name can differ from where the connection lands.
    public static function connectedDatabase(ApplicationContract $app, ?string $connection = null): string
    {
        // The write connection by name: with a read replica the default choice would ask another server.
        return (string) $app->make('db')->connection($connection)->selectOne('select current_database() as name', [], false)->name;
    }

    /**
     * The tests write through three connections: the default one, `migration` (which drops and
     * rebuilds the tables) and the tests' own copy of it. Each can be pointed elsewhere on its
     * own, so the server behind each is asked, and all must be the one database named *_test.
     */
    public static function assertOneTestDatabase(ApplicationContract $app): void
    {
        // The copy is made here, from the settings as they are now, so it is `migration` in all but name.
        $app->make('config')->set('database.connections.'.self::OWNER_CONNECTION, $app->make('config')->get('database.connections.migration'));
        $app->make('db')->purge(self::OWNER_CONNECTION);

        $default = self::serverOf($app);
        $owner = self::serverOf($app, self::OWNER_CONNECTION);

        self::assertTestDatabase($default['name']);

        if ($default !== $owner) {
            throw new RuntimeException("Refusing to run: the tests would migrate [{$owner['name']}] on [{$owner['host']}:{$owner['port']}] and run against [{$default['name']}] on [{$default['host']}:{$default['port']}], which is not the same database. DB_MIGRATION_* must name the database DB_* names.");
        }
    }

    /**
     * The database a connection lands in, as the server says: its name, address and port.
     *
     * @return array{name: string, host: string, port: int}
     */
    public static function serverOf(ApplicationContract $app, ?string $connection = null): array
    {
        $where = (array) $app->make('db')->connection($connection)->selectOne(
            "select current_database() as name, coalesce(host(inet_server_addr()), 'socket') as host, coalesce(inet_server_port(), 0) as port",
            [],
            false,
        );

        return ['name' => (string) $where['name'], 'host' => (string) $where['host'], 'port' => (int) $where['port']];
    }

    // Tests read phpunit.xml and the process environment only, never a local settings file.
    public static function readNoSettingsFile(ApplicationContract $app): void
    {
        $app->bind(LoadEnvironmentVariables::class, fn () => new class extends LoadEnvironmentVariables
        {
            public function bootstrap(ApplicationContract $app): void {}
        });
    }

    public static function assertTestDatabase(string $name): void
    {
        if (! str_ends_with($name, '_test')) {
            throw new RuntimeException("Refusing to run: the tests drop every table, and the database [{$name}] is not named *_test.");
        }
    }
}
