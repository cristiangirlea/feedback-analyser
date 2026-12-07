<?php

namespace Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Foundation\Application as ApplicationContract;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    public function createApplication(): Application
    {
        $app = require Application::inferBasePath().'/bootstrap/app.php';

        // Tests read phpunit.xml and the process environment only, never a local settings file.
        $app->bind(LoadEnvironmentVariables::class, fn () => new class extends LoadEnvironmentVariables
        {
            public function bootstrap(ApplicationContract $app): void {}
        });

        $app->make(Kernel::class)->bootstrap();

        // The suite drops every table, so before any set-up the server itself is asked where this is.
        self::assertTestDatabase(self::connectedDatabase($app));

        return $app;
    }

    // What the server says it is connected to; a configured name can differ from where the connection lands.
    public static function connectedDatabase(ApplicationContract $app, ?string $connection = null): string
    {
        // The write connection by name: with a read replica the default choice would ask another server.
        return (string) $app->make('db')->connection($connection)->selectOne('select current_database() as name', [], false)->name;
    }

    public static function assertTestDatabase(string $name): void
    {
        if (! str_ends_with($name, '_test')) {
            throw new RuntimeException("Refusing to run: the tests drop every table, and the database [{$name}] is not named *_test.");
        }
    }
}
