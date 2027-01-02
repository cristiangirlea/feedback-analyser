<?php

use Database\Factories\UserFactory;
use Illuminate\Support\Facades\DB;

it('has a named default for every limit', function () {
    expect(config('limits'))->toBe([
        'auth' => ['per_email_and_address' => 5, 'per_address' => 30, 'per_email' => 20],
        'api' => ['failed_auth_per_address' => 60, 'per_token' => 120, 'per_user' => 300],
        'exports' => ['per_user' => 3, 'seconds' => 600, 'idle_seconds' => 30, 'query_seconds' => 60],
        'uploads' => ['per_user' => 10],
    ]);
});

it('limits sign-in per email and address, without a time it keeps hidden, and without locking out another person', function () {
    config(['limits.auth.per_email_and_address' => 3]);
    $ada = actor(userAttributes: ['email' => 'ada@example.test']);
    $grace = actor(userAttributes: ['email' => 'grace@example.test']);

    foreach (range(1, 3) as $attempt) {
        call(null, 'POST', 'api/v1/login', ['email' => 'ada@example.test', 'password' => 'wrong-password'])->assertUnauthorized();
    }

    // The right password is refused too while the limit holds, however the email is written.
    $limited = call(null, 'POST', 'api/v1/login', ['email' => ' ADA@example.test', 'password' => UserFactory::PASSWORD]);
    // The email's counter refused: the address budget's numbers show, and no time.
    $limited->assertStatus(429)->assertHeader('X-RateLimit-Limit', 30)->assertHeader('X-RateLimit-Remaining', 26)
        ->assertHeaderMissing('Retry-After')->assertHeaderMissing('X-RateLimit-Reset');

    call(null, 'POST', 'api/v1/login', ['email' => 'grace@example.test', 'password' => UserFactory::PASSWORD])->assertOk();

    passRateLimitTime(61);
    call(null, 'POST', 'api/v1/login', ['email' => 'ada@example.test', 'password' => UserFactory::PASSWORD])->assertOk();
});

it('limits register and sign-in per address whatever the email', function () {
    config(['limits.auth.per_address' => 4, 'accounts.registration_open' => true]);

    foreach (range(1, 4) as $attempt) {
        call(null, 'POST', 'api/v1/register', [
            'name' => 'Person', 'email' => "person{$attempt}@example.test",
            'password' => 'a-long-enough-password', 'workspace_name' => 'Somewhere',
        ])->assertCreated();
    }

    call(null, 'POST', 'api/v1/register', [
        'name' => 'Person', 'email' => 'person5@example.test',
        'password' => 'a-long-enough-password', 'workspace_name' => 'Somewhere',
    ])->assertStatus(429)->assertHeader('Retry-After');

    call(null, 'POST', 'api/v1/login', ['email' => 'person1@example.test', 'password' => 'a-long-enough-password'])->assertStatus(429);
});

it('counts a wrong password against the sign-in limit, also beside a valid token', function () {
    config(['limits.auth.per_email_and_address' => 2]);
    $actor = actor();
    $attempt = fn () => call($actor->token, 'POST', 'api/v1/login', ['email' => $actor->user->email, 'password' => 'wrong-password']);

    $attempt()->assertUnauthorized();
    $attempt()->assertUnauthorized();
    $attempt()->assertStatus(429);
});

it('ignores a forwarded address unless the proxy is trusted', function () {
    config(['limits.auth.per_email_and_address' => 2]);
    $attempt = fn (string $forwardedFor) => $this->withHeader('X-Forwarded-For', $forwardedFor)
        ->postJson('/api/v1/login', ['email' => 'ada@example.test', 'password' => 'wrong-password']);

    expect(config('trustedproxy.proxies'))->toBeNull();

    // An invented address per request does not buy more attempts.
    $attempt('203.0.113.1')->assertUnauthorized();
    $attempt('203.0.113.2')->assertUnauthorized();
    $attempt('203.0.113.3')->assertStatus(429);

    // Behind a trusted proxy each client is counted under its own address.
    config(['trustedproxy.proxies' => ['127.0.0.1']]);
    $attempt('203.0.113.4')->assertUnauthorized();
    $attempt('203.0.113.4')->assertUnauthorized();
    $attempt('203.0.113.4')->assertStatus(429);
    $attempt('203.0.113.5')->assertUnauthorized();
});

it('limits the API per token, with Retry-After', function () {
    config(['limits.api.per_token' => 3]);
    $actor = actor();
    $second = tokenFor($actor->workspace, $actor->user)->plainText;

    foreach (range(1, 3) as $attempt) {
        call($actor->token, 'GET', 'api/v1/me')->assertOk();
    }

    $limited = call($actor->token, 'GET', 'api/v1/me');
    $limited->assertStatus(429);
    expect((int) $limited->headers->get('Retry-After'))->toBeGreaterThan(0);

    // Another token of the same person has its own count.
    call($second, 'GET', 'api/v1/me')->assertOk();
});

it('limits the API per person across their tokens', function () {
    config(['limits.api.per_token' => 100, 'limits.api.per_user' => 2]);
    $actor = actor();
    $second = tokenFor($actor->workspace, $actor->user)->plainText;
    $other = actor();

    call($actor->token, 'GET', 'api/v1/me')->assertOk();
    call($second, 'GET', 'api/v1/me')->assertOk();
    call($second, 'GET', 'api/v1/me')->assertStatus(429)->assertHeader('Retry-After');
    call($actor->token, 'GET', 'api/v1/me')->assertStatus(429);

    call($other->token, 'GET', 'api/v1/me')->assertOk();
});

it('stops a flood of bad tokens from one address without ever counting or blocking a valid token there', function () {
    config(['limits.api.failed_auth_per_address' => 3]);
    $actor = actor();
    $bad = 'fba_'.str_repeat('z', 12).'_'.str_repeat('Z', 48);

    call($bad, 'GET', 'api/v1/me')->assertUnauthorized();
    call(null, 'GET', 'api/v1/me')->assertUnauthorized();
    // Valid requests in between use none of the budget.
    call($actor->token, 'GET', 'api/v1/me')->assertOk();
    call($actor->token, 'GET', 'api/v1/me')->assertOk();
    call($bad, 'GET', 'api/v1/me')->assertUnauthorized();

    $limited = call($bad, 'GET', 'api/v1/me');
    $limited->assertStatus(429);
    $end = (int) DB::selectOne('select (extract(epoch from resets_at) * 1000000)::bigint as e from rate_limits where key = ?', [hash_hmac('sha256', 'failed-auth:127.0.0.1', config('app.key'))])->e;
    expect((int) $limited->headers->get('Retry-After'))->toBeGreaterThan(0)->toBeLessThanOrEqual(60)
        ->and((int) $limited->headers->get('X-RateLimit-Reset'))->toBe(intdiv($end + 999_999, 1_000_000));
    call(null, 'GET', 'api/v1/me')->assertStatus(429);

    // The budget is spent, and a client with a valid token behind the same address is still served.
    call($actor->token, 'GET', 'api/v1/me')->assertOk();
    call($actor->token, 'GET', "api/v1/workspaces/{$actor->workspace->id}/members")->assertOk();

    passRateLimitTime(61);
    call($bad, 'GET', 'api/v1/me')->assertUnauthorized();
});

it('limits sign-in per email across addresses', function () {
    config(['limits.auth.per_email' => 3, 'limits.auth.per_email_and_address' => 100, 'trustedproxy.proxies' => ['127.0.0.1']]);
    $ada = actor(userAttributes: ['email' => 'ada@example.test']);
    actor(userAttributes: ['email' => 'grace@example.test']);
    $attempt = fn (string $from, string $email, string $password = 'wrong-password') => $this->withHeader('X-Forwarded-For', $from)
        ->postJson('/api/v1/login', ['email' => $email, 'password' => $password]);

    // A new address for every guess does not buy a new budget against one account.
    $attempt('203.0.113.1', 'ada@example.test')->assertUnauthorized();
    $attempt('203.0.113.2', 'ADA@example.test')->assertUnauthorized();
    $attempt('203.0.113.3', 'ada@example.test')->assertUnauthorized();
    $attempt('203.0.113.4', 'ada@example.test', 'correct-horse-battery')->assertStatus(429)
        // Refused by the email's cap, which the answer does not show, so it names no time either.
        ->assertHeaderMissing('Retry-After')->assertHeaderMissing('X-RateLimit-Reset');

    // Another person is not affected, from any of those addresses.
    $attempt('203.0.113.4', 'grace@example.test', 'correct-horse-battery')->assertOk();
    expect($ada->user->email)->toBe('ada@example.test');
});

it('never throttles the health routes', function () {
    foreach (range(1, 40) as $attempt) {
        call(null, 'GET', 'healthz')->assertOk();
    }
});
