<?php

use Illuminate\Support\Facades\DB;

/*
 * Readiness needs the rate limits' table, writable by the application's role: a new image
 * started against an older schema must not take traffic. These change the schema as the owning
 * role and put it back.
 */

beforeEach(function () {
    $this->artisan('migrate', ['--database' => 'migration'])->assertSuccessful();
    $this->role = '"'.config('database.connections.pgsql.username').'"';
});

it('is ready with the rate limits table in place and writable', function () {
    $this->get('/readyz')->assertOk()->assertExactJson(['status' => 'ok']);
});

it('is not ready before the rate limits table is migrated', function () {
    asOwner()->statement('alter table rate_limits rename to rate_limits_elsewhere');

    try {
        $this->get('/readyz')->assertStatus(503)->assertExactJson(['status' => 'unavailable']);
    } finally {
        asOwner()->statement('alter table rate_limits_elsewhere rename to rate_limits');
    }
});

it('is not ready when the application role cannot write the rate limits table', function () {
    asOwner()->statement("revoke update on rate_limits from {$this->role}");

    try {
        $this->get('/readyz')->assertStatus(503)->assertExactJson(['status' => 'unavailable']);
    } finally {
        asOwner()->statement("grant update on rate_limits to {$this->role}");
    }
});

it('is not ready when the session of the write connection is read-only', function () {
    // As a read-only replica or a standby would be: the grants are all there, and no write succeeds.
    DB::statement('set default_transaction_read_only = on');

    try {
        $this->get('/readyz')->assertStatus(503)->assertExactJson(['status' => 'unavailable']);
    } finally {
        DB::statement('set default_transaction_read_only = off');
    }

    $this->get('/readyz')->assertOk();
});
