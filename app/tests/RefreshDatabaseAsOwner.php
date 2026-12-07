<?php

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;

/** The framework's trait, with the migrations run as the role that owns the tables; the tests themselves run as the application's role. */
trait RefreshDatabaseAsOwner
{
    use RefreshDatabase {
        migrateFreshUsing as private frameworkMigrateFreshUsing;
    }

    /**
     * @return array<string, mixed>
     */
    protected function migrateFreshUsing(): array
    {
        return ['--database' => 'migration'] + $this->frameworkMigrateFreshUsing();
    }
}
