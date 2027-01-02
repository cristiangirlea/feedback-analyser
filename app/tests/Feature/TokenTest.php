<?php

use App\Enums\Role;
use App\Models\ApiToken;
use App\Models\Workspace;
use App\Services\ApiTokens;
use App\Services\IssuedToken;
use App\Support\WorkspaceContext;
use Database\Factories\UserFactory;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;

it('shows a new token once and stores only its hash', function () {
    $actor = actor();

    $response = call($actor->token, 'POST', "api/v1/workspaces/{$actor->workspace->id}/tokens", ['name' => 'reporting script'])
        ->assertCreated()
        ->assertJsonPath('data.name', 'reporting script')
        ->assertJsonPath('data.user_id', $actor->user->id);

    $plain = $response->json('data.token');
    $row = everywhere('api_tokens')->where('id', $response->json('data.id'))->first();

    expect($plain)->toMatch('/\Afba_[a-z0-9]{12}_[A-Za-z0-9]{48}\z/')
        ->and($row->token_hash)->toBe(hash('sha256', $plain))
        ->and(json_encode($row))->not->toContain(substr($plain, 17))
        ->and($response->json('data.prefix'))->toBe(substr($plain, 0, 16));

    // The new token works, and no later answer carries it again.
    $list = call($plain, 'GET', "api/v1/workspaces/{$actor->workspace->id}/tokens")->assertOk();
    expect($list->getContent())->not->toContain(substr($plain, 17))
        ->and($list->getContent())->not->toContain($row->token_hash);
});

it('refuses a token that is malformed, unknown or has a wrong secret', function (Closure $forge) {
    $actor = actor();

    call($forge($actor->token), 'GET', 'api/v1/me')->assertUnauthorized();
})->with([
    'no token' => [fn (string $token): ?string => null],
    'empty' => [fn (string $token): string => ''],
    'not our format' => [fn (string $token): string => 'Bearer-something-else'],
    'right prefix, wrong secret' => [fn (string $token): string => substr($token, 0, 17).str_repeat('A', 48)],
    'unknown prefix' => [fn (string $token): string => 'fba_'.str_repeat('z', 12).'_'.substr($token, 17)],
    'trailing text' => [fn (string $token): string => $token.'x'],
    'the stored hash itself' => [fn (string $token): string => hash('sha256', $token)],
]);

it('refuses a revoked token', function () {
    $actor = actor();
    everywhere('api_tokens')->where('id', $actor->tokenId)->update(['revoked_at' => now()]);

    call($actor->token, 'GET', 'api/v1/me')->assertUnauthorized();
});

it('refuses an expired token and accepts one that has not expired yet', function () {
    $actor = actor();
    $live = tokenFor($actor->workspace, $actor->user, 'live', now()->addMinute());
    $expired = tokenFor($actor->workspace, $actor->user, 'expired', now()->addMinute());
    everywhere('api_tokens')->where('id', $expired->token->id)->update(['expires_at' => now()->subSecond()]);

    call($live->plainText, 'GET', 'api/v1/me')->assertOk();
    call($expired->plainText, 'GET', 'api/v1/me')->assertUnauthorized();
});

it('gives a sign-in token an expiry from configuration', function () {
    config(['tokens.sign_in_ttl_minutes' => 10]);
    $this->freezeTime();

    $response = call(null, 'POST', 'api/v1/register', [
        'name' => 'Ada Example', 'email' => 'ada@example.test',
        'password' => 'a-long-enough-password', 'workspace_name' => 'Ada and Company',
    ])->assertCreated();

    $expiresAt = everywhere('api_tokens')->where('workspace_id', $response->json('data.workspace.id'))->value('expires_at');
    expect($expiresAt)->toBe(now()->addMinutes(10)->format('Y-m-d H:i:s'));
});

it('kills the token of a person who lost the membership, and revives nothing when they return', function () {
    $owner = actor();
    $member = actor(Role::Editor, $owner->workspace);

    call($member->token, 'GET', 'api/v1/me')->assertOk();

    call($owner->token, 'DELETE', "api/v1/workspaces/{$owner->workspace->id}/members/{$member->user->id}")->assertNoContent();
    call($member->token, 'GET', 'api/v1/me')->assertUnauthorized();

    joinWorkspace($owner->workspace, $member->user, Role::Editor);
    call($member->token, 'GET', 'api/v1/me')->assertUnauthorized();
});

it('refuses a token whose membership row is gone even if the token was not revoked', function () {
    $owner = actor();
    $member = actor(Role::Editor, $owner->workspace);
    everywhere('memberships')->where('user_id', $member->user->id)->delete();

    call($member->token, 'GET', 'api/v1/me')->assertUnauthorized();
    call($member->token, 'GET', "api/v1/workspaces/{$owner->workspace->id}")->assertUnauthorized();
});

it('acts with the role the person holds at that moment', function () {
    $owner = actor();
    $member = actor(Role::Viewer, $owner->workspace);
    $rename = fn () => call($member->token, 'PATCH', "api/v1/workspaces/{$owner->workspace->id}", ['name' => 'Renamed']);

    $rename()->assertForbidden();

    call($owner->token, 'PATCH', "api/v1/workspaces/{$owner->workspace->id}/members/{$member->user->id}", ['role' => 'owner'])->assertOk();
    $rename()->assertOk();

    call($owner->token, 'PATCH', "api/v1/workspaces/{$owner->workspace->id}/members/{$member->user->id}", ['role' => 'editor'])->assertOk();
    $rename()->assertForbidden();
});

it('binds a token to one workspace even when its person belongs to another too', function () {
    $actor = actor();
    $other = Workspace::factory()->create();
    joinWorkspace($other, $actor->user, Role::Owner);

    call($actor->token, 'GET', "api/v1/workspaces/{$actor->workspace->id}")->assertOk();
    call($actor->token, 'GET', "api/v1/workspaces/{$other->id}")->assertNotFound();
    call($actor->token, 'GET', "api/v1/workspaces/{$other->id}/members")->assertNotFound();
});

it('records when a token was last used, at most once per interval', function () {
    $actor = actor();
    $lastUsed = fn () => everywhere('api_tokens')->where('id', $actor->tokenId)->value('last_used_at');
    expect($lastUsed())->toBeNull();

    $this->travelTo(now()->startOfSecond());
    call($actor->token, 'GET', 'api/v1/me')->assertOk();
    $first = $lastUsed();
    expect($first)->not->toBeNull();

    $this->travel(10)->seconds();
    call($actor->token, 'GET', 'api/v1/me')->assertOk();
    expect($lastUsed())->toBe($first);

    $this->travel(60)->seconds();
    call($actor->token, 'GET', 'api/v1/me')->assertOk();
    expect($lastUsed())->not->toBe($first);
});

it('lists own tokens to a member and every token to an owner', function () {
    $owner = actor(tokenName: 'owner token');
    $member = actor(Role::Editor, $owner->workspace, tokenName: 'member token');
    $uri = "api/v1/workspaces/{$owner->workspace->id}/tokens";

    expect(call($member->token, 'GET', $uri)->assertOk()->json('data.*.name'))->toBe(['member token'])
        ->and(call($owner->token, 'GET', $uri)->assertOk()->json('data.*.name'))->toBe(['owner token', 'member token']);
});

it('lets a member revoke their own token and an owner revoke anyone\'s, once', function () {
    $owner = actor();
    $member = actor(Role::Viewer, $owner->workspace);
    $spare = tokenFor($owner->workspace, $member->user, 'spare');
    $base = "api/v1/workspaces/{$owner->workspace->id}/tokens";

    call($member->token, 'DELETE', "{$base}/{$owner->tokenId}")->assertForbidden();
    call($member->token, 'DELETE', "{$base}/{$spare->token->id}")->assertNoContent();
    call($spare->plainText, 'GET', 'api/v1/me')->assertUnauthorized();

    call($owner->token, 'DELETE', "{$base}/{$member->tokenId}")->assertNoContent();
    call($member->token, 'GET', 'api/v1/me')->assertUnauthorized();

    // Revoking again changes nothing, and a missing id is simply missing.
    $revokedAt = everywhere('api_tokens')->where('id', $member->tokenId)->value('revoked_at');
    $this->travel(5)->minutes();
    call($owner->token, 'DELETE', "{$base}/{$member->tokenId}")->assertNoContent();
    expect(everywhere('api_tokens')->where('id', $member->tokenId)->value('revoked_at'))->toBe($revokedAt);
    call($owner->token, 'DELETE', "{$base}/999999")->assertNotFound();
    call($owner->token, 'DELETE', "{$base}/".str_repeat('9', 30))->assertNotFound();
});

it('refuses a token name that is missing or an expiry in the past', function () {
    $actor = actor();
    $uri = "api/v1/workspaces/{$actor->workspace->id}/tokens";

    call($actor->token, 'POST', $uri, [])->assertUnprocessable()->assertJsonValidationErrors(['name']);
    call($actor->token, 'POST', $uri, ['name' => 'old', 'expires_at' => '2000-01-01T00:00:00Z'])
        ->assertUnprocessable()->assertJsonValidationErrors(['expires_at']);
    call($actor->token, 'POST', $uri, ['name' => 'soon', 'expires_at' => now()->addDay()->toIso8601String()])
        ->assertCreated();
});

it('compares hashes, so a token equal in everything but its secret is refused', function () {
    $actor = actor();
    $tokens = app(ApiTokens::class);

    expect($tokens->resolve($actor->token)?->id)->toBe($actor->tokenId)
        ->and($tokens->resolve(substr($actor->token, 0, -1).(str_ends_with($actor->token, 'a') ? 'b' : 'a')))->toBeNull()
        ->and($tokens->resolve(null))->toBeNull();
});

it('issues only the requested abilities and lists the abilities of sessions too', function () {
    $actor = actor();
    $base = "api/v1/workspaces/{$actor->workspace->id}";
    $login = call(null, 'POST', 'api/v1/login', [
        'email' => $actor->user->email, 'password' => UserFactory::PASSWORD,
    ])->assertOk()->json('data.token');
    $both = ['read', 'write'];
    $expected = [$both, $both];
    foreach ([[], ['abilities' => ['read']], ['abilities' => $both], ['abilities' => ['write', 'read']]] as $index => $fields) {
        $abilities = $index < 2 ? ['read'] : $both;
        $expected[] = $abilities;
        $issued = call($login, 'POST', $base.'/tokens', ['name' => 'sign-in'] + $fields)
            ->assertCreated()->assertJsonPath('data.abilities', $abilities)->assertJsonMissingPath('data.can_write');
        $token = $issued->json('data.token');
        call($token, 'GET', 'api/v1/me')->assertOk();
        $write = call($token, 'POST', $base.'/sources', ['name' => 'Source '.$index]);
        if ($index < 2) {
            $write->assertForbidden()->assertExactJson(['message' => 'This token can only read.']);
        } else {
            $write->assertCreated();
        }
    }

    $list = call($login, 'GET', $base.'/tokens')->assertOk();
    expect($list->json('data.*.abilities'))->toBe($expected);
    $list->assertJsonMissingPath('data.0.can_write');
    call($login, 'POST', $base.'/tokens?abilities[]=read&abilities[]=write', ['name' => 'Report'])
        ->assertCreated()->assertJsonPath('data.abilities', ['read']);
});

it('rejects every other ability selection on the abilities field without echoing secrets', function () {
    $owner = actor();
    $uri = "api/v1/workspaces/{$owner->workspace->id}/tokens";
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
        $logged[] = [$event->message, $event->context];
    });
    foreach ([
        [], ['write'], ['read', 'read'], ['write', 'write'], ['read', 'write', 'write'],
        ['unknown'], ['read', 'other'], ['Read'], ['read', ' write '], ['read', true],
        'read', null, false, 1, [['read']], ['key' => 'read'], (object) ['read'], [$owner->token],
    ] as $invalid) {
        $refused = call($owner->token, 'POST', $uri, ['name' => 'Report', 'abilities' => $invalid])
            ->assertUnprocessable()->assertJsonValidationErrors(['abilities']);
        expect(array_keys($refused->json('errors')))->toBe(['abilities'])
            ->and(str_contains($refused->getContent(), substr($owner->token, 17)))->toBeFalse();
    }
    $this->withToken($owner->token)->post('/'.$uri, ['name' => 'Report', 'abilities' => ['read', ' write ']])
        ->assertUnprocessable()->assertJsonValidationErrors(['abilities']);

    expect(everywhere('api_tokens')->count())->toBe(1)
        ->and(str_contains(json_encode($logged), substr($owner->token, 17)))->toBeFalse()
        ->and(everywhere('audit_log')->count())->toBe(0);
});

it('charges refused writes before validation and hides a different workspace first', function () {
    $owner = actor();
    $reader = tokenFor($owner->workspace, $owner->user);
    $other = actor();
    $base = "api/v1/workspaces/{$owner->workspace->id}";
    $token = $reader->plainText;
    config(['limits.api.per_token' => 5, 'limits.api.per_user' => 6]);

    foreach ([$other->workspace->id, 99999999] as $id) {
        call($token, 'PATCH', "api/v1/workspaces/{$id}")->assertNotFound()->assertExactJson(['message' => 'Not found.']);
    }
    foreach (['api/v1/invitations/accept', $base.'/questions', $base.'/tokens'] as $uri) {
        call($token, 'POST', $uri)->assertForbidden()->assertExactJson(['message' => 'This token can only read.']);
    }
    call($token, 'POST', 'api/v1/invitations/accept')->assertTooManyRequests()->assertHeader('Retry-After');
    call($token, 'GET', 'api/v1/me')->assertTooManyRequests();
    call($owner->token, 'GET', 'api/v1/me')->assertOk();
    call($owner->token, 'GET', 'api/v1/me')->assertTooManyRequests();
});

it('shows an owner that a token was tried, also when it was refused or over its limit', function () {
    $owner = actor();
    $used = fn (IssuedToken $token) => everywhere('api_tokens')->where('id', $token->token->id)->value('last_used_at');
    config(['limits.api.per_user' => 1]);

    $refused = tokenFor($owner->workspace, $owner->user);
    call($refused->plainText, 'POST', 'api/v1/workspaces', ['name' => 'Another'])->assertForbidden();
    expect($used($refused))->not->toBeNull();

    $limited = tokenFor($owner->workspace, $owner->user);
    call($limited->plainText, 'GET', 'api/v1/me')->assertTooManyRequests();
    expect($used($limited))->not->toBeNull();
});

it('judges a read-only token by the method a request names, not by the one it was sent with', function () {
    $ran = [];
    Route::middleware('api')->any('api/v1/probe', function (Request $request) use (&$ran) {
        $ran[] = $request->method();

        return response()->noContent();
    });
    $owner = actor();
    $reader = tokenFor($owner->workspace, $owner->user)->plainText;
    $send = fn (string $token, string $named) => $this->withToken($token)->post('/api/v1/probe', [], ['X-HTTP-Method-Override' => $named]);
    $form = fn (string $token, string $named) => $this->withToken($token)->post('/api/v1/probe', ['_method' => $named]);

    foreach (['PUT', 'PATCH', 'DELETE'] as $named) {
        $send($reader, $named)->assertForbidden();
        $form($reader, $named)->assertForbidden();
    }
    expect($ran)->toBe([]);

    // Whatever such a request reaches as a read is a route that reads.
    foreach (['GET', 'HEAD'] as $named) {
        $send($reader, $named);
        $form($reader, $named);
    }
    expect(array_diff($ran, ['GET', 'HEAD']))->toBe([]);

    $ran = [];
    $send($owner->token, 'PATCH')->assertNoContent();
    $form($owner->token, 'DELETE')->assertNoContent();
    expect($ran)->toBe(['PATCH', 'DELETE']);
});

it('creates no token whose abilities nobody chose', function () {
    $owner = actor();

    $token = fn () => new ApiToken([
        'user_id' => $owner->user->id, 'name' => 'Report', 'prefix' => 'abcdefgh', 'token_hash' => str_repeat('a', 64),
    ]);
    foreach (['save', 'saveQuietly'] as $save) {
        expect(fn () => app(WorkspaceContext::class)->run($owner->workspace->id, fn () => $token()->{$save}()))
            ->toThrow(LogicException::class, 'A token is issued with its abilities.');
    }
    expect(everywhere('api_tokens')->count())->toBe(1);
});

it('keeps the read ceiling through role changes and honours revocation and expiry', function () {
    $owner = actor();
    $member = actor(Role::Owner, $owner->workspace);
    $base = "api/v1/workspaces/{$owner->workspace->id}";
    $issued = call($member->token, 'POST', $base.'/tokens', ['name' => 'Report'])->assertCreated()->json('data');
    $reader = $issued['token'];

    foreach (['editor', 'viewer', 'owner'] as $role) {
        call($owner->token, 'PATCH', $base.'/members/'.$member->user->id, ['role' => $role])->assertOk();
        call($reader, 'GET', $base)->assertOk()->assertJsonPath('data.role', $role);
        call($reader, 'GET', $base.'/invitations')->assertStatus($role === 'owner' ? 200 : 403);
        call($reader, 'POST', $base.'/sources', ['name' => 'Survey'])->assertForbidden()
            ->assertExactJson(['message' => 'This token can only read.']);
    }

    $revoke = $base.'/tokens/'.$issued['id'];
    call($reader, 'DELETE', $revoke)->assertForbidden();
    call($owner->token, 'DELETE', $revoke)->assertNoContent();
    call($reader, 'GET', 'api/v1/me')->assertUnauthorized();
    call($reader, 'POST', 'api/v1/logout')->assertUnauthorized();

    $short = tokenFor($owner->workspace, $member->user, expiresAt: now()->addMinute());
    call($short->plainText, 'GET', 'api/v1/me')->assertOk();
    $this->travel(2)->minutes();
    call($short->plainText, 'GET', 'api/v1/me')->assertUnauthorized();
    call($short->plainText, 'POST', 'api/v1/logout')->assertUnauthorized();
});

it('checks the write ability again on the locked row', function () {
    $owner = actor();
    $changed = false;
    DB::listen(function (QueryExecuted $query) use ($owner, &$changed): void {
        if (! $changed && str_contains($query->sql, 'from "memberships"') && str_contains($query->sql, 'for update')) {
            $changed = true;
            everywhere('api_tokens')->where('id', $owner->tokenId)->update(['can_write' => false]);
        }
    });

    call($owner->token, 'POST', "api/v1/workspaces/{$owner->workspace->id}/sources", ['name' => 'Survey'])
        ->assertForbidden()->assertExactJson(['message' => 'This token can only read.']);
    expect($changed)->toBeTrue()->and(everywhere('sources')->count())->toBe(0);
});

it('keeps the full role for registration, invitation and workspace sign-in sessions', function () {
    config(['accounts.registration_open' => true]);
    $owner = actor();
    $credentials = ['email' => 'join@example.test', 'password' => UserFactory::PASSWORD];
    $registered = call(null, 'POST', 'api/v1/register', $credentials + [
        'name' => 'Jo', 'workspace_name' => 'Original', 'abilities' => ['read'],
    ])->assertCreated()->json('data');
    $invited = call(null, 'POST', 'api/v1/register', [
        'invitation' => inviteTo($owner->workspace, 'invited@example.test')['plainText'],
        'name' => 'Alex', 'password' => UserFactory::PASSWORD,
    ])->assertCreated()->json('data');
    $joined = call(null, 'POST', 'api/v1/invitations/accept', $credentials + [
        'secret' => inviteTo($owner->workspace, $credentials['email'])['plainText'],
    ])->assertOk()->json('data');
    $switched = call(null, 'POST', 'api/v1/login', $credentials + [
        'workspace_id' => $registered['workspace']['id'],
    ])->assertOk()->json('data');

    foreach ([$registered, $invited, $joined, $switched] as $index => $session) {
        $base = 'api/v1/workspaces/'.$session['workspace']['id'];
        call($session['token'], 'POST', $base.'/sources', ['name' => 'Source '.$index])->assertCreated();
        call($session['token'], 'POST', 'api/v1/logout')->assertNoContent();
    }
});

it('protects a new API route without a token rule of its own', function () {
    Route::middleware('api')->post('api/v1/probe', fn () => response()->noContent());
    $owner = actor();
    $reader = tokenFor($owner->workspace, $owner->user);
    call(null, 'POST', 'api/v1/probe')->assertUnauthorized();
    call($reader->plainText, 'POST', 'api/v1/probe')->assertForbidden()
        ->assertExactJson(['message' => 'This token can only read.']);
    call($owner->token, 'POST', 'api/v1/probe')->assertNoContent();
});
