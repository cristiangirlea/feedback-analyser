<?php

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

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
        // A fresh migration drops tables, not functions, and the retrieval package will not take over a function it finds.
        DB::connection(TestCase::OWNER_CONNECTION)->statement('drop function if exists retrieval_searches_refuse_update() cascade');

        DB::connection(TestCase::OWNER_CONNECTION)->statement('drop schema if exists public_checkpoints cascade');

        return ['--database' => 'migration'] + $this->frameworkMigrateFreshUsing();
    }
}
