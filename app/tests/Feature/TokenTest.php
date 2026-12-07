<?php

use App\Enums\Role;
use App\Models\Workspace;
use App\Services\ApiTokens;
use Illuminate\Support\Facades\DB;

it('shows a new token once and stores only its hash', function () {
    $actor = actor();

    $response = call($actor->token, 'POST', "api/v1/workspaces/{$actor->workspace->id}/tokens", ['name' => 'reporting script'])
        ->assertCreated()
        ->assertJsonPath('data.name', 'reporting script')
        ->assertJsonPath('data.user_id', $actor->user->id);

    $plain = $response->json('data.token');
    $row = DB::table('api_tokens')->where('id', $response->json('data.id'))->first();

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
    DB::table('api_tokens')->where('id', $actor->tokenId)->update(['revoked_at' => now()]);

    call($actor->token, 'GET', 'api/v1/me')->assertUnauthorized();
});

it('refuses an expired token and accepts one that has not expired yet', function () {
    $actor = actor();
    $live = tokenFor($actor->workspace, $actor->user, 'live', now()->addMinute());
    $expired = tokenFor($actor->workspace, $actor->user, 'expired', now()->addMinute());
    DB::table('api_tokens')->where('id', $expired->token->id)->update(['expires_at' => now()->subSecond()]);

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

    $expiresAt = DB::table('api_tokens')->where('workspace_id', $response->json('data.workspace.id'))->value('expires_at');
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
    DB::table('memberships')->where('user_id', $member->user->id)->delete();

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
    $lastUsed = fn () => DB::table('api_tokens')->where('id', $actor->tokenId)->value('last_used_at');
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
    $revokedAt = DB::table('api_tokens')->where('id', $member->tokenId)->value('revoked_at');
    $this->travel(5)->minutes();
    call($owner->token, 'DELETE', "{$base}/{$member->tokenId}")->assertNoContent();
    expect(DB::table('api_tokens')->where('id', $member->tokenId)->value('revoked_at'))->toBe($revokedAt);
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
