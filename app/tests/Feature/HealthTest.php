<?php

use App\Providers\AppServiceProvider;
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

it('reports not ready without a usable application key', function (string $key) {
    config(['app.key' => $key]);

    call(null, 'GET', 'readyz')->assertStatus(503)->assertExactJson(['status' => 'unavailable']);
})->with(['empty' => [''], 'too short' => ['base64:c2hvcnQ=']]);

it('refuses to serve without a usable application key, while a console command still runs', function () {
    config(['app.key' => '']);
    $serving = fn (bool $serving) => (fn () => $this->isRunningInConsole = ! $serving)->call($this->app);

    expect(fn () => (new AppServiceProvider($this->app))->register())->not->toThrow(RuntimeException::class);

    $serving(true);
    try {
        expect(fn () => (new AppServiceProvider($this->app))->register())->toThrow(RuntimeException::class, 'APP_KEY is empty or not a valid key');
    } finally {
        $serving(false);
    }
});

it('answers an unknown address as JSON', function () {
    call(null, 'GET', 'no-such-page')->assertNotFound()->assertExactJson(['message' => 'Not found.']);
});
