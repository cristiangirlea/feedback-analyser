<?php

use App\Enums\Role;
use App\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

it('makes the creator the owner of a new workspace, reachable after signing in to it', function () {
    $actor = actor(Role::Viewer);

    $created = call($actor->token, 'POST', 'api/v1/workspaces', ['name' => 'Side Project'])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Side Project')
        ->assertJsonPath('data.role', 'owner');
    $newId = $created->json('data.id');

    // The token still acts in its own workspace only.
    call($actor->token, 'GET', "api/v1/workspaces/{$newId}")->assertNotFound();
    expect(call($actor->token, 'GET', 'api/v1/workspaces')->json('data.*.role'))->toBe(['viewer', 'owner']);

    $token = call(null, 'POST', 'api/v1/login', [
        'email' => $actor->user->email, 'password' => UserFactory::PASSWORD, 'workspace_id' => $newId,
    ])->assertOk()->json('data.token');

    call($token, 'PATCH', "api/v1/workspaces/{$newId}", ['name' => 'Side Project Two'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Side Project Two');
});

it('validates a workspace name', function () {
    $actor = actor();

    call($actor->token, 'POST', 'api/v1/workspaces', ['name' => ''])->assertUnprocessable();
    call($actor->token, 'PATCH', "api/v1/workspaces/{$actor->workspace->id}", ['name' => str_repeat('n', 121)])
        ->assertUnprocessable()->assertJsonValidationErrors(['name']);
});

it('lists the members of the workspace with their roles', function () {
    $owner = actor(userAttributes: ['name' => 'Olive Owner', 'email' => 'olive@example.test']);
    $viewer = actor(Role::Viewer, $owner->workspace, ['name' => 'Vik Viewer', 'email' => 'vik@example.test']);
    actor(userAttributes: ['email' => 'elsewhere@example.test']);

    call($viewer->token, 'GET', "api/v1/workspaces/{$owner->workspace->id}/members")
        ->assertOk()
        ->assertExactJson([
            'data' => [
                ['user_id' => $owner->user->id, 'name' => 'Olive Owner', 'email' => 'olive@example.test', 'role' => 'owner'],
                ['user_id' => $viewer->user->id, 'name' => 'Vik Viewer', 'email' => 'vik@example.test', 'role' => 'viewer'],
            ],
            'meta' => ['per_page' => 50, 'next_cursor' => null],
        ]);
});

it('refuses an invitation with a bad address or role', function () {
    $owner = actor();
    $uri = "api/v1/workspaces/{$owner->workspace->id}/members";

    call($owner->token, 'POST', $uri, ['email' => 'not-an-email', 'role' => 'viewer'])
        ->assertUnprocessable()->assertJsonValidationErrors(['email']);
    call($owner->token, 'POST', $uri, ['email' => 'person@example.test', 'role' => 'admin'])
        ->assertUnprocessable()->assertJsonValidationErrors(['role']);

    expect(everywhere('invitations')->count())->toBe(0);
});

it('never removes or demotes the last owner', function () {
    $owner = actor();
    $editor = actor(Role::Editor, $owner->workspace);
    $self = "api/v1/workspaces/{$owner->workspace->id}/members/{$owner->user->id}";

    call($owner->token, 'PATCH', $self, ['role' => 'editor'])->assertStatus(409);
    call($owner->token, 'DELETE', $self)->assertStatus(409);
    call($owner->token, 'PATCH', $self, ['role' => 'owner'])->assertOk();

    expect(everywhere('memberships')->where('user_id', $owner->user->id)->value('role'))->toBe('owner');

    // With a second owner, the first may step down, and then manages nothing.
    call($owner->token, 'PATCH', "api/v1/workspaces/{$owner->workspace->id}/members/{$editor->user->id}", ['role' => 'owner'])->assertOk();
    call($owner->token, 'PATCH', $self, ['role' => 'viewer'])->assertOk()->assertJsonPath('data.role', 'viewer');
    call($owner->token, 'DELETE', "api/v1/workspaces/{$owner->workspace->id}/members/{$editor->user->id}")->assertForbidden();

    // The remaining owner is now the last one.
    call($editor->token, 'DELETE', "api/v1/workspaces/{$owner->workspace->id}/members/{$editor->user->id}")->assertStatus(409);
});

it('lets an owner leave when another owner remains', function () {
    $owner = actor();
    $second = actor(Role::Owner, $owner->workspace);

    call($owner->token, 'DELETE', "api/v1/workspaces/{$owner->workspace->id}/members/{$owner->user->id}")->assertNoContent();
    call($owner->token, 'GET', 'api/v1/me')->assertUnauthorized();
    call($second->token, 'GET', "api/v1/workspaces/{$owner->workspace->id}/members")->assertOk()->assertJsonCount(1, 'data');
});

it('answers a person who is not a member as missing', function () {
    $owner = actor();
    $stranger = User::factory()->create();
    $base = "api/v1/workspaces/{$owner->workspace->id}/members";

    call($owner->token, 'PATCH', "{$base}/{$stranger->id}", ['role' => 'editor'])->assertNotFound();
    call($owner->token, 'DELETE', "{$base}/{$stranger->id}")->assertNotFound();
    call($owner->token, 'DELETE', "{$base}/not-a-number")->assertNotFound();
});

it('revokes only the removed person\'s tokens, and only in this workspace', function () {
    $owner = actor();
    $member = actor(Role::Editor, $owner->workspace);
    $elsewhere = actor(Role::Owner);
    joinWorkspace($elsewhere->workspace, $member->user, Role::Viewer);
    $memberElsewhere = tokenFor($elsewhere->workspace, $member->user);

    call($owner->token, 'DELETE', "api/v1/workspaces/{$owner->workspace->id}/members/{$member->user->id}")->assertNoContent();

    call($member->token, 'GET', 'api/v1/me')->assertUnauthorized();
    call($owner->token, 'GET', 'api/v1/me')->assertOk();
    call($memberElsewhere->plainText, 'GET', 'api/v1/me')->assertOk();
    call($elsewhere->token, 'GET', 'api/v1/me')->assertOk();
});

it('does not let a person be deleted while they hold a membership or a token', function () {
    // The sole owner of two workspaces: a cascade would leave both without an owner.
    $owner = actor();
    $second = actor();
    joinWorkspace($second->workspace, $owner->user, Role::Owner);
    everywhere('memberships')->where('user_id', $second->user->id)->delete();
    everywhere('api_tokens')->where('user_id', $second->user->id)->delete();

    $delete = fn () => DB::transaction(fn () => DB::table('users')->where('id', $owner->user->id)->delete());

    expect($delete)->toThrow(QueryException::class);
    expect(everywhere('memberships')->where('user_id', $owner->user->id)->where('role', 'owner')->count())->toBe(2);

    // Tokens alone hold the person as well; with neither left, the row can go.
    everywhere('memberships')->where('user_id', $owner->user->id)->delete();
    expect($delete)->toThrow(QueryException::class);
    everywhere('api_tokens')->where('user_id', $owner->user->id)->delete();
    expect($delete())->toBe(1);
});
