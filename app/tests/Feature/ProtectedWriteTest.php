<?php

use App\Enums\Role;
use App\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../Support/tools.php';

/**
 * Every protected write of one workspace, by name, for an owner, a member to act on, a token
 * of that member and a pending invitation. The role matrix proves this list has every route.
 *
 * @return array<string, array{string, string, array<string, mixed>}>
 */
function protectedWrites(object $owner, object $target, int $invitationId, string $secretForOwner, int $sourceId, int $importId): array
{
    $base = "api/v1/workspaces/{$owner->workspace->id}";

    return [
        'sign out' => ['POST', 'api/v1/logout', []],
        'create a workspace' => ['POST', 'api/v1/workspaces', ['name' => 'Another One']],
        'accept an invitation' => ['POST', 'api/v1/invitations/accept', ['secret' => $secretForOwner]],
        'erase' => ['DELETE', $base, ['name' => $owner->workspace->name, 'password' => UserFactory::PASSWORD]],
        'rename' => ['PATCH', $base, ['name' => 'Renamed']],
        'invite' => ['POST', "{$base}/members", ['email' => 'someone@example.test', 'role' => 'viewer']],
        'change a role' => ['PATCH', "{$base}/members/{$target->user->id}", ['role' => 'editor']],
        'remove a member' => ['DELETE', "{$base}/members/{$target->user->id}", []],
        'revoke an invitation' => ['DELETE', "{$base}/invitations/{$invitationId}", []],
        'create a token' => ['POST', "{$base}/tokens", ['name' => 'replacement']],
        'revoke a token' => ['DELETE', "{$base}/tokens/{$target->tokenId}", []],
        'create a source' => ['POST', "{$base}/sources", ['name' => 'Survey']],
        'rename a source' => ['PATCH', "{$base}/sources/{$sourceId}", ['name' => 'Renamed source']],
        'delete a source' => ['DELETE', "{$base}/sources/{$sourceId}", []],
        'upload a file' => ['POST', "{$base}/sources/{$sourceId}/imports", ['file' => uploadOf("comment\nA new file\n")]],
        'start an import' => ['POST', "{$base}/imports/{$importId}/start", ['column_mapping' => ['text' => 'comment']]],
        'skip a held row' => ['POST', "{$base}/imports/{$importId}/skip", ['hold' => '00000000-0000-4000-8000-000000000000']],
        'resume a held import' => ['POST', "{$base}/imports/{$importId}/resume", ['hold' => '00000000-0000-4000-8000-000000000000']],
    ];
}

function writeFixture(): array
{
    $owner = actor(userAttributes: ['email' => 'owner@example.test']);
    $target = actor(Role::Viewer, $owner->workspace, ['email' => 'target@example.test']);
    $pending = inviteTo($owner->workspace, 'pending@example.test');
    $elsewhere = actor();
    $forOwner = inviteTo($elsewhere->workspace, 'owner@example.test');

    $source = sourceIn($owner->workspace);
    $import = upload($owner, $source, "comment\nAlready here\n")->assertCreated()->json('data.id');

    stubBridge();

    $themes = themeWriteCases($owner);
    $theme = (int) explode('/', $themes['accept theme'][1])[5];
    $run = reviewFixture($owner, $theme);
    $base = "api/v1/workspaces/{$owner->workspace->id}";
    $question = questionIn($owner->workspace);
    $writes = [
        // Ask needs a committed fixture, so StoredAnswerTest checks its locks after the writer returns.
        'ask' => ['POST', "{$base}/questions", ['question' => 'Why?']],
        'rate question' => ['PUT', "{$base}/questions/{$question}/feedback", ['feedback' => 'up']],
        'start investigation' => ['POST', "{$base}/themes/{$theme}/investigations", []],
        'edit draft' => ['PATCH', "{$base}/investigations/{$run}/draft", ['revision' => 1, 'type' => 'help_article']],
        'approve draft' => ['POST', "{$base}/investigations/{$run}/approve", ['revision' => 1]],
        'reject draft' => ['POST', "{$base}/investigations/{$run}/reject", ['revision' => 1]],
    ];

    return [$owner, $writes + $themes + protectedWrites($owner, $target, $pending['invitation']->id, $forOwner['plainText'], $source->id, $import)];
}

/**
 * @return array<string, int>
 */
function rowCounts(): array
{
    return [
        'workspaces' => everywhere('workspaces')->count(),
        'memberships' => everywhere('memberships')->count(),
        'live tokens' => everywhere('api_tokens')->whereNull('revoked_at')->count(),
        'tokens' => everywhere('api_tokens')->count(),
        'pending invitations' => everywhere('invitations')->whereNull('revoked_at')->whereNull('accepted_at')->count(),
        'invitations' => everywhere('invitations')->count(),
        'names' => everywhere('workspaces')->where('name', 'Renamed')->count(),
        'editors' => everywhere('memberships')->where('role', 'editor')->count(),
        'sources' => everywhere('sources')->pluck('name', 'id')->all(),
        'imports' => everywhere('imports')->pluck('status', 'id')->all(),
        'import rows' => everywhere('import_rows')->count(),
        'questions' => everywhere('questions')->pluck('feedback', 'id')->all(),
        'runs' => everywhere('agent_runs')->pluck('status', 'id')->all(),
        'drafts' => everywhere('drafts')->pluck('revision', 'id')->all(),
        'audit entries' => everywhere('audit_log')->count(),
        'uploads' => count(Storage::disk('uploads')->allFiles()),
    ];
}

it('writes nothing when the bearer token was revoked after the request was authenticated', function (string $write, string $how) {
    [$owner, $writes] = writeFixture();
    [$method, $uri, $body] = $writes[$write];
    $before = rowCounts();

    // The token dies between authentication and the write: here, as the write takes its first lock.
    $done = false;
    DB::listen(function (QueryExecuted $query) use (&$done, $owner, $how): void {
        if (! $done && str_contains($query->sql, 'from "memberships"') && str_contains($query->sql, 'for update')) {
            $done = true;
            everywhere('api_tokens')->where('id', $owner->tokenId)->update(
                $how === 'revoked' ? ['revoked_at' => now()] : ['expires_at' => now()->subSecond()],
            );
        }
    });

    call($owner->token, $method, $uri, $body)->assertUnauthorized()->assertExactJson(['message' => 'Unauthenticated.']);

    // Nothing at all: the refused write is rolled back whole (here that undoes the planted change too).
    expect($done)->toBeTrue()->and(rowCounts())->toBe($before);
})->with([
    'sign out', 'create a workspace', 'accept an invitation', 'rename', 'erase', 'invite', 'change a role',
    'remove a member', 'revoke an invitation', 'create a token', 'revoke a token',
    'create a source', 'rename a source', 'delete a source', 'upload a file', 'start an import',
    'skip a held row', 'resume a held import',
    'rate question', 'start investigation', 'edit draft', 'approve draft', 'reject draft',
    'accept theme', 'archive theme', 'rename theme', 'move segments', 'merge themes', 'split theme',
])->with(['revoked', 'expired']);

it('has a case above for every route that writes with a token', function () {
    [, $writes] = writeFixture();
    // An id in an address and a placeholder in a route both become "*".
    $covered = collect($writes)->map(fn (array $write): string => $write[0].' '.preg_replace('#(?<=/)\d+(?=/|$)#', '*', $write[1]))->unique()->sort()->values()->all();

    // MCP uses POST for reads. The database tests cover the audit that precedes each call.
    $routes = collect(array_diff(registeredRoutes(), TOOL_ROUTES, ['POST api/v1/mcp']))
        ->reject(fn (string $route): bool => str_starts_with($route, 'GET ') || in_array($route, ['POST api/v1/register', 'POST api/v1/login'], true))
        ->map(fn (string $route): string => preg_replace('/\{[a-z]+\}/', '*', $route))
        ->sort()->values()->all();

    expect($covered)->toBe($routes);
});

it('takes its locks in one order: memberships in a single query by id, then tokens, then invitations', function (string $write) {
    [$owner, $writes] = writeFixture();
    // The locks of the request are the ones under test: a job it queues runs in a worker, not here.
    config(['queue.default' => 'database']);
    [$method, $uri, $body] = $writes[$write];

    // A skip or a resume needs an import that masking holds.
    if (preg_match('#/imports/(\d+)/(skip|resume)$#', $uri, $held) === 1) {
        everywhere('imports')->where('id', (int) $held[1])->update(['status' => 'parsed', 'mask_hold_id' => '00000000-0000-4000-8000-000000000000', 'mask_held_line' => 2, 'mask_held_reason' => 'mask_timed_out', 'mask_held_at' => now()->utc()]);
    }

    $locks = [];
    DB::listen(function (QueryExecuted $query) use (&$locks): void {
        if (preg_match('/^select .* from "(workspaces|memberships|api_tokens|invitations)".* for update$/', $query->sql, $match) === 1) {
            $locks[] = ['table' => $match[1], 'sql' => $query->sql];
        }
    });

    $status = call($owner->token, $method, $uri, $body)->status();
    expect($status)->toBeLessThan(300);

    $tables = array_column($locks, 'table');
    $rank = ['workspaces' => 0, 'memberships' => 1, 'api_tokens' => 2, 'invitations' => 3];
    $ranks = array_map(fn (string $table): int => $rank[$table], $tables);
    $sorted = $ranks;
    sort($sorted);

    // The workspace row first and once, then every membership in one query by id, then the rest.
    expect(array_slice($tables, 0, 3))->toBe(['workspaces', 'memberships', 'api_tokens'])
        ->and($ranks)->toBe($sorted, "{$write} took a lock out of order: ".implode(', ', $tables))
        ->and(array_count_values($tables)['workspaces'])->toBe(1)
        ->and(array_count_values($tables)['memberships'])->toBe(1)
        ->and($locks[1]['sql'])->toContain('order by "id" asc');
})->with([
    'sign out', 'create a workspace', 'accept an invitation', 'rename', 'erase', 'invite', 'change a role',
    'remove a member', 'revoke an invitation', 'create a token', 'revoke a token',
    'create a source', 'rename a source', 'delete a source', 'upload a file', 'start an import',
    'skip a held row', 'resume a held import',
    'rate question', 'start investigation', 'edit draft', 'approve draft', 'reject draft',
    'accept theme', 'archive theme', 'rename theme', 'move segments', 'merge themes', 'split theme',
]);

it('keeps the same lock order when signing in, which only issues a token', function () {
    $person = actor(userAttributes: ['email' => 'person@example.test']);

    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        if (preg_match('/^select .* from "(workspaces|memberships|api_tokens|invitations)".* for update$/', $query->sql, $match) === 1) {
            $statements[] = 'lock '.$match[1];
        } elseif (str_starts_with($query->sql, 'insert into "api_tokens"')) {
            $statements[] = 'insert token';
        }
    });

    call(null, 'POST', 'api/v1/login', ['email' => 'person@example.test', 'password' => UserFactory::PASSWORD])->assertOk();

    // The workspace row before the membership, and both before the row that refers to the workspace.
    expect($statements)->toBe(['lock workspaces', 'lock memberships', 'insert token'])
        ->and($person->user->id)->toBeInt();
});

it('locks the person a write is about together with the owners, not afterwards', function () {
    [$owner, $writes] = writeFixture();
    $bindings = [];
    DB::listen(function (QueryExecuted $query) use (&$bindings): void {
        if (str_contains($query->sql, 'from "memberships"') && str_contains($query->sql, 'for update')) {
            $bindings[] = $query->bindings;
        }
    });

    [$method, $uri, $body] = $writes['remove a member'];
    call($owner->token, $method, $uri, $body)->assertNoContent();

    $target = User::query()->where('email', 'target@example.test')->value('id');
    expect($bindings)->toHaveCount(1)
        ->and($bindings[0])->toContain($owner->user->id, $target);
});

it('refuses to invite the address of a current member, and says no more than the member list does', function () {
    $owner = actor(userAttributes: ['email' => 'owner@example.test']);
    actor(Role::Viewer, $owner->workspace, ['email' => 'member@example.test']);
    User::factory()->create(['email' => 'account@example.test']);
    $invite = fn (string $email) => call($owner->token, 'POST', "api/v1/workspaces/{$owner->workspace->id}/members", ['email' => $email, 'role' => 'owner']);

    $invite('member@example.test')->assertUnprocessable()->assertJsonValidationErrors(['email']);
    $invite(' OWNER@example.test')->assertUnprocessable()->assertJsonValidationErrors(['email']);

    // An account that is not a member here is invited like an address with no account.
    $invite('account@example.test')->assertCreated();
    $invite('nobody@example.test')->assertCreated();
    expect(everywhere('invitations')->orderBy('id')->pluck('email')->all())->toBe(['account@example.test', 'nobody@example.test']);
});

it('revokes the pending invitations of a removed member, so removal cannot be undone with one', function () {
    $owner = actor();
    $second = actor(Role::Owner, $owner->workspace, ['email' => 'second@example.test']);
    // Issued before the route refused it, or to an address that joined another way since.
    $back = inviteTo($owner->workspace, 'second@example.test', Role::Owner);
    $unrelated = inviteTo($owner->workspace, 'unrelated@example.test');
    $elsewhere = actor();
    $otherWorkspace = inviteTo($elsewhere->workspace, 'second@example.test');
    joinWorkspace($elsewhere->workspace, $second->user, Role::Viewer);
    $inOther = tokenFor($elsewhere->workspace, $second->user)->plainText;

    call($owner->token, 'DELETE', "api/v1/workspaces/{$owner->workspace->id}/members/{$second->user->id}")->assertNoContent();

    expect(everywhere('invitations')->where('id', $back['invitation']->id)->value('revoked_at'))->not->toBeNull()
        ->and(everywhere('invitations')->where('id', $unrelated['invitation']->id)->value('revoked_at'))->toBeNull()
        ->and(everywhere('invitations')->where('id', $otherWorkspace['invitation']->id)->value('revoked_at'))->toBeNull();

    // Signed in elsewhere, the removed owner cannot come back with the old secret.
    call($inOther, 'POST', 'api/v1/invitations/accept', ['secret' => $back['plainText']])->assertUnprocessable();
    call(null, 'POST', 'api/v1/invitations/accept', ['email' => 'second@example.test', 'password' => UserFactory::PASSWORD, 'secret' => $back['plainText']])
        ->assertUnprocessable();
    expect(everywhere('memberships')->where('workspace_id', $owner->workspace->id)->pluck('user_id')->all())->toBe([$owner->user->id]);
});

it('lets a person with no workspace left join again with their password and an invitation', function () {
    $owner = actor();
    renameWorkspace($owner->workspace, 'Second Home');
    $former = actor(Role::Viewer, null, ['email' => 'former@example.test']);
    everywhere('api_tokens')->where('user_id', $former->user->id)->delete();
    everywhere('memberships')->where('user_id', $former->user->id)->delete();
    $credentials = ['email' => ' Former@example.test', 'password' => UserFactory::PASSWORD];

    // Stuck without it: no workspace to sign in to, and the address already has an account.
    call(null, 'POST', 'api/v1/login', $credentials)->assertForbidden();
    $secret = call($owner->token, 'POST', "api/v1/workspaces/{$owner->workspace->id}/members", ['email' => 'former@example.test', 'role' => 'editor'])
        ->assertCreated()->json('data.secret');
    call(null, 'POST', 'api/v1/register', ['name' => 'Again', 'password' => 'a-long-enough-password', 'invitation' => $secret])->assertUnprocessable();

    $joined = call(null, 'POST', 'api/v1/invitations/accept', $credentials + ['secret' => $secret])->assertOk();

    $joined->assertJsonPath('data.user.email', 'former@example.test')
        ->assertJsonPath('data.workspace', ['id' => $owner->workspace->id, 'name' => 'Second Home', 'role' => 'editor']);
    call($joined->json('data.token'), 'GET', "api/v1/workspaces/{$owner->workspace->id}")->assertOk()->assertJsonPath('data.role', 'editor');
    call(null, 'POST', 'api/v1/login', $credentials)->assertOk();

    // Used up, and the token is a sign-in token with an expiry.
    call(null, 'POST', 'api/v1/invitations/accept', $credentials + ['secret' => $secret])->assertUnprocessable();
    expect(everywhere('api_tokens')->where('user_id', $former->user->id)->where('name', 'sign-in')->whereNotNull('expires_at')->count())->toBe(2);
});

it('answers the password form of accept like sign-in: one answer for a bad email or password, and its limits', function () {
    config(['limits.auth.per_email_and_address' => 3]);
    $owner = actor();
    $person = actor(userAttributes: ['email' => 'person@example.test']);
    $secret = inviteTo($owner->workspace, 'person@example.test')['plainText'];
    $accept = fn (array $body) => call(null, 'POST', 'api/v1/invitations/accept', $body + ['secret' => $secret]);

    $wrongPassword = $accept(['email' => 'person@example.test', 'password' => 'not-the-password'])->assertUnauthorized();
    $unknownEmail = $accept(['email' => 'nobody@example.test', 'password' => 'not-the-password'])->assertUnauthorized();
    $signIn = call(null, 'POST', 'api/v1/login', ['email' => 'person@example.test', 'password' => 'not-the-password'])->assertUnauthorized();

    expect($wrongPassword->json())->toBe($unknownEmail->json())->toBe($signIn->json());

    // The right password with somebody else's invitation is as unusable as an unknown secret.
    $other = actor(userAttributes: ['email' => 'other@example.test']);
    $accept(['email' => 'other@example.test', 'password' => UserFactory::PASSWORD])->assertUnprocessable()->assertJsonValidationErrors(['secret']);

    // Sign-in's budget for this email and address is shared, and spent by now.
    $accept(['email' => 'person@example.test', 'password' => 'not-the-password'])->assertUnauthorized();
    // Refused by the email's counter, whose time sign-in never shows.
    $accept(['email' => 'person@example.test', 'password' => UserFactory::PASSWORD])->assertStatus(429)->assertHeaderMissing('Retry-After');
    expect(everywhere('memberships')->where('user_id', $person->user->id)->count())->toBe(1)
        ->and($other->user->id)->toBeInt();
});

it('still checks a token in full when one is sent to the route that also takes a password', function () {
    $owner = actor();
    $person = actor(userAttributes: ['email' => 'person@example.test']);
    $secret = inviteTo($owner->workspace, 'person@example.test')['plainText'];
    everywhere('api_tokens')->where('id', $person->tokenId)->update(['revoked_at' => now()]);

    // A dead token is refused; the password in the same request is not a way round it.
    call($person->token, 'POST', 'api/v1/invitations/accept', ['secret' => $secret, 'email' => 'person@example.test', 'password' => UserFactory::PASSWORD])
        ->assertUnauthorized();
    expect(everywhere('memberships')->where('user_id', $person->user->id)->count())->toBe(1);
});

it('answers a deadlock or a serialisation failure from the database with 503 and Retry-After, never 500', function (string $state) {
    $owner = actor();
    $thrown = false;
    DB::listen(function (QueryExecuted $query) use (&$thrown, $state): void {
        if (! $thrown && str_contains($query->sql, 'from "memberships"') && str_contains($query->sql, 'for update')) {
            $thrown = true;
            // The database itself raises the error, with the state under test.
            DB::statement("do $$ begin raise exception 'gave up' using errcode = '{$state}'; end $$");
        }
    });

    call($owner->token, 'PATCH', "api/v1/workspaces/{$owner->workspace->id}", ['name' => 'Renamed'])
        ->assertStatus(503)
        ->assertHeader('Retry-After', '1')
        ->assertExactJson(['message' => 'The request collided with another one. Try again.']);

    expect($thrown)->toBeTrue()
        ->and(everywhere('workspaces')->where('name', 'Renamed')->exists())->toBeFalse();
})->with(['deadlock detected' => ['40P01'], 'serialisation failure' => ['40001'], 'lock not available' => ['55P03']]);
