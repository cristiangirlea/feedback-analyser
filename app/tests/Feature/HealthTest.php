<?php

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

it('answers the liveness probe without a token', function () {
    call(null, 'GET', 'healthz')->assertOk()->assertExactJson(['status' => 'ok']);
});

it('answers the readiness probe when the database answers', function () {
    call(null, 'GET', 'readyz')->assertOk()->assertExactJson(['status' => 'ok']);
});

it('reports not ready, without detail, when the database cannot be reached', function () {
    DB::listen(function (QueryExecuted $query): void {
        if ($query->sql === 'select 1') {
            throw new RuntimeException('connection refused by db.example.invalid');
        }
    });

    call(null, 'GET', 'readyz')->assertStatus(503)->assertExactJson(['status' => 'unavailable']);
});

it('answers an unknown address as JSON', function () {
    call(null, 'GET', 'no-such-page')->assertNotFound()->assertExactJson(['message' => 'Not found.']);
});
