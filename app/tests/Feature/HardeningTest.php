<?php

use App\Enums\Role;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Support\BootChecks;
use Database\Factories\UserFactory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

it('refuses a name that holds a token or an invitation secret', function () {
    $owner = actor();
    $invitation = inviteTo($owner->workspace, 'person@example.test')['plainText'];
    $base = "api/v1/workspaces/{$owner->workspace->id}";

    foreach ([$owner->token, $invitation, "my token is {$owner->token}, keep it"] as $secret) {
        call($owner->token, 'POST', "{$base}/tokens", ['name' => $secret])->assertUnprocessable()->assertJsonValidationErrors(['name']);
        call($owner->token, 'PATCH', $base, ['name' => $secret])->assertUnprocessable()->assertJsonValidationErrors(['name']);
        call($owner->token, 'POST', 'api/v1/workspaces', ['name' => $secret])->assertUnprocessable()->assertJsonValidationErrors(['name']);
    }

    config(['accounts.registration_open' => true]);
    call(null, 'POST', 'api/v1/register', [
        'name' => $owner->token, 'email' => 'new@example.test', 'password' => 'a-long-enough-password', 'workspace_name' => $invitation,
    ])->assertUnprocessable()->assertJsonValidationErrors(['name', 'workspace_name']);
    call(null, 'POST', 'api/v1/register', ['name' => $owner->token, 'password' => 'a-long-enough-password', 'invitation' => $invitation])
        ->assertUnprocessable()->assertJsonValidationErrors(['name']);
    call($owner->token, 'POST', "{$base}/members", ['email' => "{$owner->token}@example.test", 'role' => 'viewer'])
        ->assertUnprocessable()->assertJsonValidationErrors(['email']);

    // No list can now show a live secret, and an ordinary name with the marker in it still passes.
    expect(call($owner->token, 'GET', "{$base}/tokens")->getContent())->not->toContain(substr($owner->token, 17));
    call($owner->token, 'POST', "{$base}/tokens", ['name' => 'fba_ export job'])->assertCreated();
});

it('stores a token expiry given with an offset as the same instant in UTC', function () {
    $owner = actor();

    $created = call($owner->token, 'POST', "api/v1/workspaces/{$owner->workspace->id}/tokens", [
        'name' => 'offset', 'expires_at' => '2031-01-01T10:00:00+02:00',
    ])->assertCreated()->assertJsonPath('data.expires_at', '2031-01-01T08:00:00Z');

    expect(everywhere('api_tokens')->where('id', $created->json('data.id'))->value('expires_at'))->toBe('2031-01-01 08:00:00');

    // It dies at that instant, not two hours later.
    $this->travelTo('2031-01-01 07:59:00');
    call($created->json('data.token'), 'GET', 'api/v1/me')->assertOk();
    $this->travelTo('2031-01-01 08:00:01');
    call($created->json('data.token'), 'GET', 'api/v1/me')->assertUnauthorized();
});

it('stores an expiry as UTC whatever time zone the value carries', function () {
    $owner = actor();
    $issued = tokenFor($owner->workspace, $owner->user, 'zoned', new DateTimeImmutable('2031-06-01 12:00:00', new DateTimeZone('America/New_York')));

    expect(everywhere('api_tokens')->where('id', $issued->token->id)->value('expires_at'))->toBe('2031-06-01 16:00:00');
});

it('answers an error the same with and without debug mode, with no detail of the failure', function (bool $debug) {
    config(['app.debug' => $debug]);
    $owner = actor();
    $viewer = actor(Role::Viewer, $owner->workspace);
    DB::listen(function (QueryExecuted $query): void {
        if (str_starts_with($query->sql, 'insert into "api_tokens"')) {
            // A real database error, with the statement's values in its message.
            DB::statement('insert into api_tokens (id, workspace_id, user_id, name, prefix, token_hash) values (1, -1, -1, ?, ?, ?)', ['leaky-name', 'leakyprefix1', str_repeat('f', 64)]);
        }
    });

    $failed = call($owner->token, 'POST', "api/v1/workspaces/{$owner->workspace->id}/tokens", ['name' => 'boom']);

    $failed->assertStatus(500)->assertExactJson(['message' => 'Server Error']);
    expect($failed->getContent())->not->toContain('leaky', 'SQLSTATE', 'insert into', 'trace', 'exception', '.php');

    // The other kinds of error carry a message and nothing else.
    call($owner->token, 'GET', 'api/v1/workspaces/999999')->assertNotFound()->assertExactJson(['message' => 'Not found.']);
    call($owner->token, 'PUT', 'api/v1/me')->assertStatus(405)->assertJsonStructure(['message'])->assertJsonMissingPath('trace')->assertJsonMissingPath('exception');
    call($viewer->token, 'PATCH', "api/v1/workspaces/{$owner->workspace->id}", ['name' => 'No'])
        ->assertForbidden()->assertExactJson(['message' => 'This action is unauthorized.']);
    call(null, 'GET', 'api/v1/me')->assertUnauthorized()->assertExactJson(['message' => 'Unauthenticated.']);
})->with(['debug off' => [false], 'debug on' => [true]]);

it('refuses to boot in production with debug on', function () {
    $channels = config('logging.channels');

    expect(fn () => BootChecks::run('production', true, 'stderr', $channels))->toThrow(RuntimeException::class, 'APP_DEBUG must be false');

    BootChecks::run('production', false, 'stderr', $channels);
    BootChecks::run('local', true, 'stderr', $channels);

    // The provider runs the check with the real settings at boot.
    $this->app->detectEnvironment(fn () => 'production');
    config(['app.debug' => true]);
    expect(fn () => (new AppServiceProvider($this->app))->register())->toThrow(RuntimeException::class, 'APP_DEBUG must be false');
});

it('refuses to boot with a log channel that is not configured, instead of falling back unredacted', function (mixed $channel, array $stack) {
    $channels = config('logging.channels');
    $channels['stack']['channels'] = $stack;

    expect(fn () => BootChecks::run('production', false, $channel, $channels))->toThrow(RuntimeException::class, 'is not configured');
})->with([
    'unknown channel' => ['no-such-channel', ['stderr']],
    'empty' => ['', ['stderr']],
    'not set' => [null, ['stderr']],
    'the emergency logger itself' => ['emergency', ['stderr']],
    'a stack with an unknown member' => ['stack', ['stderr', 'no-such-channel']],
]);

it('boots with every channel this application configures', function () {
    $channels = config('logging.channels');

    foreach (['stack', 'single', 'stderr', 'none'] as $channel) {
        BootChecks::run('production', false, $channel, $channels);
    }

    config(['logging.default' => 'no-such-channel']);
    expect(fn () => (new AppServiceProvider($this->app))->register())->toThrow(RuntimeException::class, 'is not configured');
});

it('runs only against a database the server itself names *_test', function () {
    expect(fn () => TestCase::assertTestDatabase('feedback'))->toThrow(RuntimeException::class, 'Refusing to run')
        ->and(fn () => TestCase::assertTestDatabase('feedback_test_copy'))->toThrow(RuntimeException::class)
        ->and(fn () => TestCase::assertTestDatabase(''))->toThrow(RuntimeException::class);

    TestCase::assertTestDatabase('feedback_test');
    expect(TestCase::connectedDatabase($this->app))->toEndWith('_test');

    // A connection can report one name and land in another database; the server's answer is what counts.
    config(['database.connections.elsewhere' => ['database' => 'feedback_test', 'connect_via_database' => 'postgres'] + config('database.connections.pgsql')]);
    $elsewhere = DB::connection('elsewhere');

    expect($elsewhere->getDatabaseName())->toBe('feedback_test')
        ->and(TestCase::connectedDatabase($this->app, 'elsewhere'))->toBe('postgres')
        ->and(fn () => TestCase::assertTestDatabase(TestCase::connectedDatabase($this->app, 'elsewhere')))->toThrow(RuntimeException::class, 'Refusing to run');

    DB::disconnect('elsewhere');
});

it('asks the connection that writes, not one that only reads', function () {
    // Reads go to one database and writes to another, as with a replica; the suite writes, so that one counts.
    config(['database.connections.split' => [
        'read' => ['database' => 'postgres'],
        'write' => ['database' => 'feedback_test'],
    ] + config('database.connections.pgsql')]);

    expect(DB::connection('split')->selectOne('select current_database() as name')->name)->toBe('postgres')
        ->and(TestCase::connectedDatabase($this->app, 'split'))->toBe('feedback_test');

    DB::disconnect('split');
});

it('refuses to boot when the chosen log channel cannot be built', function (array $settings, string $message) {
    config($settings + ['logging.default' => 'stderr']);

    expect(fn () => (new AppServiceProvider($this->app))->register())->toThrow(RuntimeException::class, $message);
})->with([
    'a level that does not exist' => [['logging.channels.stderr.level' => 'loud'], 'cannot be built'],
    'a member of the stack with a bad level' => [['logging.default' => 'stack', 'logging.channels.stack.channels' => ['single'], 'logging.channels.single.level' => 'loud'], 'cannot be built'],
    'a stack that names itself' => [['logging.default' => 'stack', 'logging.channels.stack.channels' => ['stack']], 'must not stack itself'],
    'a stack inside a stack' => [['logging.default' => 'stack', 'logging.channels.stack.channels' => ['outer'], 'logging.channels.outer' => ['driver' => 'stack', 'channels' => ['stack']]], 'must not stack itself'],
]);

it('hands the fallback logger a record without statement values when the channel breaks after boot', function () {
    // A level that cannot be built: the framework then writes through its logger of last resort,
    // which no tap reaches. Set after boot, so only what is handed to the logger protects the record.
    $path = storage_path('logs/test-'.bin2hex(random_bytes(6)).'.log');
    config(['logging.default' => 'single', 'logging.channels.single.level' => 'loud', 'logging.channels.emergency.path' => $path]);
    Log::forgetChannel('single');
    $owner = actor();

    try {
        try {
            DB::transaction(fn () => DB::table('users')->insert(['name' => 'Twin', 'email' => $owner->user->email, 'password' => 'twin-password-hash']));
        } catch (QueryException $e) {
            report($e);
        }
        report(new RuntimeException("a client sent {$owner->token}"));

        $written = (string) file_get_contents($path);
    } finally {
        @unlink($path);
    }

    expect($written)->toContain('Using emergency logger', 'insert into', 'fba_'.$owner->prefix.'_[redacted]')
        ->and($written)->not->toContain('twin-password-hash', $owner->user->email, substr($owner->token, 17));
});

it('brings a stored hash to the current cost when its person signs in, and not before', function () {
    $owner = actor();
    // Made at another cost than the one configured for the tests.
    $old = password_hash(UserFactory::PASSWORD, PASSWORD_BCRYPT, ['cost' => 5]);
    DB::table('users')->where('id', $owner->user->id)->update(['password' => $old]);
    $stored = fn (): string => DB::table('users')->where('id', $owner->user->id)->value('password');
    expect(Hash::needsRehash($old))->toBeTrue();

    call(null, 'POST', 'api/v1/login', ['email' => $owner->user->email, 'password' => 'not-the-password'])->assertUnauthorized();
    expect($stored())->toBe($old);

    call(null, 'POST', 'api/v1/login', ['email' => $owner->user->email, 'password' => UserFactory::PASSWORD])->assertOk();
    expect($stored())->not->toBe($old)
        ->and(Hash::needsRehash($stored()))->toBeFalse()
        ->and(Hash::check(UserFactory::PASSWORD, $stored()))->toBeTrue();

    call(null, 'POST', 'api/v1/login', ['email' => $owner->user->email, 'password' => UserFactory::PASSWORD])->assertOk();
});

it('refuses a password that holds a NUL byte with a field error', function () {
    $password = 'a-long-enough'.chr(0).'password';
    $owner = actor();
    $secret = inviteTo($owner->workspace, 'new@example.test')['plainText'];

    call(null, 'POST', 'api/v1/register', ['name' => 'New', 'password' => $password, 'invitation' => $secret])
        ->assertUnprocessable()->assertJsonPath('errors.password.0', 'The password must not contain a NUL character.');
    call(null, 'POST', 'api/v1/login', ['email' => $owner->user->email, 'password' => $password])
        ->assertUnprocessable()->assertJsonValidationErrors(['password']);
    call(null, 'POST', 'api/v1/invitations/accept', ['email' => $owner->user->email, 'password' => $password, 'secret' => $secret])
        ->assertUnprocessable()->assertJsonValidationErrors(['password']);

    config(['accounts.registration_open' => true]);
    call(null, 'POST', 'api/v1/register', ['name' => 'New', 'email' => 'first@example.test', 'password' => $password, 'workspace_name' => 'W'])
        ->assertUnprocessable()->assertJsonValidationErrors(['password']);

    expect(DB::table('users')->count())->toBe(1);
});

it('allows no cross-origin browser call unless an origin is listed', function () {
    expect(config('cors.allowed_origins'))->toBe([]);
    $preflight = fn (string $origin) => $this->withHeaders(['Origin' => $origin, 'Access-Control-Request-Method' => 'POST'])
        ->options('/api/v1/login');

    expect($preflight('https://elsewhere.example.invalid')->headers->has('Access-Control-Allow-Origin'))->toBeFalse();

    config(['cors.allowed_origins' => ['https://app.example.invalid']]);
    expect($preflight('https://app.example.invalid')->headers->get('Access-Control-Allow-Origin'))->toBe('https://app.example.invalid')
        ->and($preflight('https://elsewhere.example.invalid')->headers->get('Access-Control-Allow-Origin'))->not->toBe('https://elsewhere.example.invalid');
});

it('issues no token to a person who is not a member of the workspace', function () {
    $owner = actor();
    $stranger = User::factory()->create();
    $seen = [];
    DB::listen(function (QueryExecuted $query) use (&$seen): void {
        $seen[] = $query->sql;
    });

    expect(fn () => tokenFor($owner->workspace, $stranger))->toThrow(AuthorizationException::class);
    expect(everywhere('api_tokens')->where('user_id', $stranger->id)->count())->toBe(0);

    // The membership is read under a row lock in the transaction that inserts the token.
    $seen = [];
    tokenFor($owner->workspace, $owner->user);
    $lock = collect($seen)->search(fn (string $sql) => str_contains($sql, 'from "memberships"') && str_contains($sql, 'for update'));
    $insert = collect($seen)->search(fn (string $sql) => str_starts_with($sql, 'insert into "api_tokens"'));
    expect($lock)->not->toBeFalse()->and($insert)->toBeGreaterThan($lock);
});
