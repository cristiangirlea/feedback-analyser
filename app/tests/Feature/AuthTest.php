<?php

use App\Enums\Role;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Secret;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

function registration(array $overrides = []): array
{
    return $overrides + [
        'name' => 'Ada Example',
        'email' => 'ada@example.test',
        'password' => 'a-long-enough-password',
        'workspace_name' => 'Ada and Company',
    ];
}

it('lets the first person of an installation register with a workspace and a working token', function () {
    expect(config('accounts.registration_open'))->toBeFalse();

    $response = call(null, 'POST', 'api/v1/register', registration())->assertCreated();

    $response->assertJsonPath('data.user.email', 'ada@example.test')
        ->assertJsonPath('data.workspace.name', 'Ada and Company')
        ->assertJsonPath('data.workspace.role', 'owner');

    call($response->json('data.token'), 'GET', 'api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.user.name', 'Ada Example')
        ->assertJsonPath('data.current_workspace_id', $response->json('data.workspace.id'))
        ->assertJsonCount(1, 'data.workspaces');
});

it('closes registration after the first account, with one answer whatever the address', function () {
    User::factory()->create(['email' => 'taken@example.test']);

    $fresh = call(null, 'POST', 'api/v1/register', registration(['email' => 'fresh@example.test']));
    $taken = call(null, 'POST', 'api/v1/register', registration(['email' => 'taken@example.test']));
    $empty = call(null, 'POST', 'api/v1/register', []);

    $fresh->assertForbidden()->assertExactJson(['message' => 'Registration is by invitation.']);
    expect($taken->status())->toBe(403)
        ->and($taken->json())->toBe($fresh->json())
        ->and($empty->json())->toBe($fresh->json())
        ->and(User::query()->count())->toBe(1);
});

it('registers anyone when registration is open', function () {
    config(['accounts.registration_open' => true]);
    User::factory()->create();

    call(null, 'POST', 'api/v1/register', registration())->assertCreated();
});

it('stores the email in lower case and the password as a hash made by the server', function () {
    call(null, 'POST', 'api/v1/register', registration(['email' => '  Ada@Example.TEST ']))->assertCreated();

    $row = DB::table('users')->where('email', 'ada@example.test')->first();

    expect($row)->not->toBeNull()
        ->and($row->password)->not->toBe('a-long-enough-password')
        ->and(Hash::check('a-long-enough-password', $row->password))->toBeTrue();
});

it('treats a hash-shaped password as the literal text it is', function () {
    // A cheap hash of a short password, sent as the password itself.
    $hashShaped = password_hash('short', PASSWORD_BCRYPT, ['cost' => 4]);

    call(null, 'POST', 'api/v1/register', registration(['password' => $hashShaped]))->assertCreated();

    expect(DB::table('users')->value('password'))->not->toBe($hashShaped);
    call(null, 'POST', 'api/v1/login', ['email' => 'ada@example.test', 'password' => 'short'])->assertUnauthorized();
    call(null, 'POST', 'api/v1/login', ['email' => 'ada@example.test', 'password' => $hashShaped])->assertOk();
});

it('refuses a password longer than 72 bytes, counted in bytes, at register and at sign-in', function () {
    $tooLong = str_repeat('€', 25);
    $longest = str_repeat('€', 24);
    expect(mb_strlen($tooLong))->toBe(25)->and(strlen($tooLong))->toBe(75)->and(strlen($longest))->toBe(72);

    call(null, 'POST', 'api/v1/register', registration(['password' => $tooLong]))
        ->assertUnprocessable()
        ->assertJsonPath('errors.password.0', 'The password must not be longer than 72 bytes; accented and non-Latin characters count as several.');

    call(null, 'POST', 'api/v1/register', registration(['password' => $longest]))->assertCreated();
    call(null, 'POST', 'api/v1/login', ['email' => 'ada@example.test', 'password' => $longest])->assertOk();

    // The same first 72 bytes with more after them is not the password.
    call(null, 'POST', 'api/v1/login', ['email' => 'ada@example.test', 'password' => $longest.'x'])
        ->assertUnprocessable()->assertJsonValidationErrors(['password']);
});

it('reads credentials from the body only, never from the address', function () {
    $actor = actor();
    $query = http_build_query(['email' => $actor->user->email, 'password' => UserFactory::PASSWORD]);

    call(null, 'POST', "api/v1/login?{$query}")->assertUnprocessable()->assertJsonValidationErrors(['email', 'password']);
    call(null, 'POST', 'api/v1/login?password='.UserFactory::PASSWORD, ['email' => $actor->user->email])
        ->assertUnprocessable()->assertJsonValidationErrors(['password']);

    config(['accounts.registration_open' => true]);
    call(null, 'POST', 'api/v1/register?'.http_build_query(registration()))
        ->assertUnprocessable()->assertJsonValidationErrors(['name', 'email', 'password', 'workspace_name']);
    expect(User::query()->count())->toBe(1);
});

it('refuses a registration that is incomplete, weak or a duplicate', function (array $overrides, string $field) {
    config(['accounts.registration_open' => true]);
    User::factory()->create(['email' => 'taken@example.test']);

    call(null, 'POST', 'api/v1/register', registration($overrides))
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field]);

    expect(User::query()->count())->toBe(1);
})->with([
    'short password' => [['password' => 'too-short'], 'password'],
    'no workspace name' => [['workspace_name' => ''], 'workspace_name'],
    'not an email' => [['email' => 'not-an-email'], 'email'],
    'email in use' => [['email' => 'Taken@example.test'], 'email'],
    'email as a list' => [['email' => ['a@example.test']], 'email'],
]);

it('answers a registration that loses a race for its email like any duplicate', function () {
    config(['accounts.registration_open' => true]);

    // The other registration lands after validation passed and before this one writes.
    $landed = false;
    DB::listen(function (QueryExecuted $query) use (&$landed): void {
        if (! $landed && str_starts_with($query->sql, 'select') && str_contains($query->sql, '"users"')) {
            $landed = true;
            DB::table('users')->insert(['name' => 'First', 'email' => 'ada@example.test', 'password' => 'x']);
        }
    });

    call(null, 'POST', 'api/v1/register', registration())
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['email']);

    // The loser's transaction is undone whole (here that takes the planted row with it).
    expect($landed)->toBeTrue()
        ->and(DB::table('users')->where('name', 'Ada Example')->exists())->toBeFalse()
        ->and(everywhere('workspaces')->count())->toBe(0);
});

it('signs in a person with one workspace without asking which', function () {
    $actor = actor(Role::Editor);

    call(null, 'POST', 'api/v1/login', ['email' => $actor->user->email, 'password' => UserFactory::PASSWORD])
        ->assertOk()
        ->assertJsonPath('data.workspace.id', $actor->workspace->id)
        ->assertJsonPath('data.workspace.role', 'editor')
        ->assertJsonStructure(['data' => ['token', 'user' => ['id', 'name', 'email']]]);
});

it('signs in and registers beside any bearer that is not a run token, as it does without one', function () {
    $actor = actor();
    $run = Secret::generate(Secret::RUN)['plainText'];
    foreach ([$actor->token, 'nonsense', substr($run, 0, -1), 'fba'.substr($run, 3)] as $bearer) {
        call($bearer, 'POST', 'api/v1/login', ['email' => $actor->user->email, 'password' => UserFactory::PASSWORD])->assertOk();
        call($bearer, 'POST', 'api/v1/register', registration())->assertForbidden()->assertExactJson(['message' => 'Registration is by invitation.']);
    }

    call($run, 'POST', 'api/v1/login', ['email' => $actor->user->email, 'password' => UserFactory::PASSWORD])->assertUnauthorized();
});

it('signs in through the API a person of two workspaces, who sees each with the right role', function () {
    $user = User::factory()->create(['email' => 'two@example.test']);
    $first = Workspace::factory()->create(['name' => 'First Works']);
    $second = Workspace::factory()->create(['name' => 'Second Works']);
    joinWorkspace($first, $user, Role::Owner);
    joinWorkspace($second, $user, Role::Viewer);
    $credentials = ['email' => 'two@example.test', 'password' => UserFactory::PASSWORD];

    $expected = [
        ['id' => $first->id, 'name' => 'First Works', 'role' => 'owner'],
        ['id' => $second->id, 'name' => 'Second Works', 'role' => 'viewer'],
    ];

    // Without a choice the answer lists the workspaces to choose from.
    call(null, 'POST', 'api/v1/login', $credentials)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['workspace_id'])
        ->assertJsonPath('workspaces', $expected);

    $asOwner = call(null, 'POST', 'api/v1/login', $credentials + ['workspace_id' => $first->id])
        ->assertOk()
        ->assertJsonPath('data.workspace', $expected[0])
        ->json('data.token');

    $asViewer = call(null, 'POST', 'api/v1/login', $credentials + ['workspace_id' => $second->id])
        ->assertOk()
        ->assertJsonPath('data.workspace', $expected[1])
        ->json('data.token');

    call($asOwner, 'GET', 'api/v1/me')->assertOk()
        ->assertJsonPath('data.current_workspace_id', $first->id)
        ->assertJsonPath('data.workspaces', $expected);
    call($asViewer, 'GET', 'api/v1/me')->assertOk()
        ->assertJsonPath('data.current_workspace_id', $second->id)
        ->assertJsonPath('data.workspaces', $expected);
    call($asViewer, 'GET', 'api/v1/workspaces')->assertOk()->assertJsonPath('data', $expected);

    // Each token carries the role of its own workspace, and acts nowhere else.
    call($asOwner, 'PATCH', "api/v1/workspaces/{$first->id}", ['name' => 'First Renamed'])->assertOk();
    call($asViewer, 'PATCH', "api/v1/workspaces/{$second->id}", ['name' => 'No'])->assertForbidden();
    call($asViewer, 'GET', "api/v1/workspaces/{$second->id}")->assertOk()->assertJsonPath('data.role', 'viewer');
    call($asOwner, 'GET', "api/v1/workspaces/{$second->id}")->assertNotFound();
    call($asViewer, 'PATCH', "api/v1/workspaces/{$first->id}", ['name' => 'No'])->assertNotFound();
});

it('answers the same, with the same work, for an unknown email and a wrong password', function () {
    $actor = actor();
    $wrong = ['email' => $actor->user->email, 'password' => 'not-the-password'];
    $unknown = ['email' => 'nobody@example.test', 'password' => 'not-the-password'];

    // The first sign-in of a deployment makes the placeholder hash; after that nobody makes one.
    call(null, 'POST', 'api/v1/login', $unknown)->assertUnauthorized();

    $real = Hash::driver();
    $measure = function (array $credentials) use ($real): array {
        $spy = new class($real) implements Hasher
        {
            public int $checks = 0;

            public int $made = 0;

            public function __construct(private readonly Hasher $real) {}

            public function info($hashedValue)
            {
                return $this->real->info($hashedValue);
            }

            public function make($value, array $options = [])
            {
                $this->made++;

                return $this->real->make($value, $options);
            }

            public function check($value, $hashedValue, array $options = [])
            {
                $this->checks++;

                return $this->real->check($value, $hashedValue, $options);
            }

            public function needsRehash($hashedValue, array $options = [])
            {
                return $this->real->needsRehash($hashedValue, $options);
            }
        };
        Hash::swap($spy);

        $queries = 0;
        // The rate limits count every sign-in alike; what is compared is the sign-in's own work.
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            if (! str_contains($query->sql, 'rate_limits') && ! str_contains($query->sql, 'clock_timestamp()')) {
                $queries++;
            }
        });
        $before = $queries;
        $response = call(null, 'POST', 'api/v1/login', $credentials);

        return ['status' => $response->status(), 'body' => $response->json(), 'checks' => $spy->checks, 'made' => $spy->made, 'queries' => $queries - $before];
    };

    $wrongPassword = $measure($wrong);
    $unknownEmail = $measure($unknown);

    // Asserted: the same answer, exactly one hash check each, no hash made, the same number of queries.
    // Not asserted: wall-clock time, which a test cannot measure reliably; equal work is what bounds it.
    expect($wrongPassword)->toBe(['status' => 401, 'body' => ['message' => 'The email or password is wrong.'], 'checks' => 1, 'made' => 0, 'queries' => 1])
        ->and($unknownEmail)->toBe($wrongPassword);
});

it('does not sign a person in to a workspace that is not theirs', function () {
    $actor = actor();
    $other = Workspace::factory()->create(['name' => 'Somebody Else']);

    $notTheirs = call(null, 'POST', 'api/v1/login', [
        'email' => $actor->user->email, 'password' => UserFactory::PASSWORD, 'workspace_id' => $other->id,
    ])->assertUnprocessable();
    $missing = call(null, 'POST', 'api/v1/login', [
        'email' => $actor->user->email, 'password' => UserFactory::PASSWORD, 'workspace_id' => 999999,
    ])->assertUnprocessable();

    // The same answer whether the workspace exists or not, and never its name.
    expect($notTheirs->json())->toBe($missing->json());
    expect($notTheirs->getContent())->not->toContain('Somebody Else');
});

it('refuses to sign in a person who belongs to no workspace', function () {
    $user = User::factory()->create();

    call(null, 'POST', 'api/v1/login', ['email' => $user->email, 'password' => UserFactory::PASSWORD])
        ->assertForbidden()
        ->assertJsonMissingPath('data.token');
});

it('revokes the token on sign-out', function () {
    $actor = actor();

    call($actor->token, 'POST', 'api/v1/logout')->assertNoContent();
    call($actor->token, 'GET', 'api/v1/me')->assertUnauthorized();

    expect(everywhere('api_tokens')->where('id', $actor->tokenId)->value('revoked_at'))->not->toBeNull();
});
