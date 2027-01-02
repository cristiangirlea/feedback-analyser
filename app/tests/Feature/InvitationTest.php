<?php

use App\Enums\Role;
use App\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Support\Facades\DB;

function invite(object $owner, string $email, string $role = 'editor')
{
    return call($owner->token, 'POST', "api/v1/workspaces/{$owner->workspace->id}/members", ['email' => $email, 'role' => $role]);
}

it('answers an invitation the same whether or not the address has an account, and names no account', function () {
    $owner = actor();
    $known = User::factory()->create(['name' => 'Known Person', 'email' => 'known@example.test']);
    $member = actor(Role::Viewer, $owner->workspace, ['name' => 'Already Here', 'email' => 'member@example.test']);

    $shape = function (string $email) use ($owner): array {
        $response = invite($owner, $email)->assertCreated();
        $data = $response->json('data');
        expect($data['secret'])->toMatch('/\Afbi_[a-z0-9]{12}_[A-Za-z0-9]{48}\z/')
            ->and($data['email'])->toBe($email)
            ->and($data['role'])->toBe('editor');

        // What is left once the values that differ by design are taken out.
        return [$response->status(), array_keys($data)];
    };

    $unknown = $shape('unknown@example.test');
    expect($shape('known@example.test'))->toBe($unknown)
        ->and($unknown[1])->toBe(['id', 'email', 'role', 'expires_at', 'created_at', 'secret']);

    $all = invite($owner, 'known@example.test')->getContent();
    expect($all)->not->toContain('Known Person')->not->toContain('"name"')->not->toContain('user_id');
    expect($known->id)->toBeInt();

    // Nobody became a member by being invited.
    expect(everywhere('memberships')->where('workspace_id', $owner->workspace->id)->count())->toBe(2);
    expect($member->user->id)->toBeInt();
});

it('stores only a hash of the secret, with an expiry from configuration, in UTC', function () {
    config(['tokens.invitation_ttl_minutes' => 90]);
    $this->travelTo('2030-03-01 10:00:00');
    $owner = actor();

    $data = invite($owner, 'new@example.test')->assertCreated()->json('data');
    $row = everywhere('invitations')->where('id', $data['id'])->first();

    expect($row->secret_hash)->toBe(hash('sha256', $data['secret']))
        ->and(json_encode($row))->not->toContain(substr($data['secret'], 17))
        ->and($row->expires_at)->toBe('2030-03-01 11:30:00')
        ->and($data['expires_at'])->toBe('2030-03-01T11:30:00Z');
});

it('has a default life of seven days', function () {
    expect(config('tokens.invitation_ttl_minutes'))->toBe(7 * 24 * 60);
});

it('lists pending invitations to an owner without their secrets, and revokes one', function () {
    $owner = actor();
    $first = invite($owner, 'first@example.test', 'viewer')->json('data');
    $second = invite($owner, 'second@example.test')->json('data');
    $base = "api/v1/workspaces/{$owner->workspace->id}/invitations";

    $list = call($owner->token, 'GET', $base)->assertOk();
    expect($list->json('data.*.email'))->toBe(['first@example.test', 'second@example.test'])
        ->and(array_keys($list->json('data.0')))->toBe(['id', 'email', 'role', 'expires_at', 'created_at'])
        ->and($list->getContent())->not->toContain(substr($first['secret'], 17))
        ->and($list->getContent())->not->toContain(hash('sha256', $first['secret']));

    call($owner->token, 'DELETE', "{$base}/{$first['id']}")->assertNoContent();
    call($owner->token, 'DELETE', "{$base}/{$first['id']}")->assertNoContent();
    call($owner->token, 'DELETE', "{$base}/999999")->assertNotFound();
    expect(call($owner->token, 'GET', $base)->json('data.*.email'))->toBe(['second@example.test']);

    // The revoked secret no longer works, the other still does.
    $invited = actor(userAttributes: ['email' => 'first@example.test']);
    call($invited->token, 'POST', 'api/v1/invitations/accept', ['secret' => $first['secret']])->assertUnprocessable();
    expect($second['id'])->toBeInt();
});

it('keeps one working secret per address: a new invitation replaces the pending one', function () {
    $owner = actor();
    $old = invite($owner, 'person@example.test', 'viewer')->json('data');
    $new = invite($owner, 'person@example.test', 'editor')->json('data');
    $invited = actor(userAttributes: ['email' => 'person@example.test']);

    call($invited->token, 'POST', 'api/v1/invitations/accept', ['secret' => $old['secret']])->assertUnprocessable();
    call($invited->token, 'POST', 'api/v1/invitations/accept', ['secret' => $new['secret']])
        ->assertOk()->assertJsonPath('data.role', 'editor');
});

it('lets the invited person accept once, and only the person with that address', function () {
    $owner = actor();
    renameWorkspace($owner->workspace, 'Inviting Works');
    $secret = invite($owner, 'invited@example.test', 'viewer')->json('data.secret');
    $invited = actor(userAttributes: ['email' => 'invited@example.test']);
    $someoneElse = actor(userAttributes: ['email' => 'else@example.test']);

    // The wrong person, and a secret that never existed, get the same answer and no workspace name.
    $wrongPerson = call($someoneElse->token, 'POST', 'api/v1/invitations/accept', ['secret' => $secret])->assertUnprocessable();
    $unknown = call($someoneElse->token, 'POST', 'api/v1/invitations/accept', ['secret' => 'fbi_'.str_repeat('z', 12).'_'.str_repeat('Z', 48)])->assertUnprocessable();
    expect($wrongPerson->json())->toBe($unknown->json())
        ->and($wrongPerson->getContent())->not->toContain('Inviting Works');

    call($invited->token, 'POST', 'api/v1/invitations/accept', ['secret' => $secret])
        ->assertOk()
        ->assertExactJson(['data' => ['id' => $owner->workspace->id, 'name' => 'Inviting Works', 'role' => 'viewer']]);

    // Used up; and the membership is real: signing in to that workspace works with the role given.
    call($invited->token, 'POST', 'api/v1/invitations/accept', ['secret' => $secret])->assertUnprocessable();
    call(null, 'POST', 'api/v1/login', [
        'email' => 'invited@example.test', 'password' => UserFactory::PASSWORD, 'workspace_id' => $owner->workspace->id,
    ])->assertOk()->assertJsonPath('data.workspace.role', 'viewer');
    expect(call($owner->token, 'GET', "api/v1/workspaces/{$owner->workspace->id}/invitations")->json('data'))->toBe([]);
});

it('refuses an expired invitation and one for a person who is already a member', function () {
    $owner = actor();
    $member = actor(Role::Viewer, $owner->workspace, ['email' => 'member@example.test']);
    // Made directly: the route refuses to invite a member, and one invited before joining must still be stopped.
    $forMember = inviteTo($owner->workspace, 'member@example.test', Role::Owner)['plainText'];
    $late = invite($owner, 'late@example.test')->json('data.secret');
    $lateComer = actor(userAttributes: ['email' => 'late@example.test']);

    call($member->token, 'POST', 'api/v1/invitations/accept', ['secret' => $forMember])->assertStatus(409);
    expect(everywhere('memberships')->where('user_id', $member->user->id)->value('role'))->toBe('viewer');

    $this->travel(7)->days();
    $this->travel(1)->minutes();
    $fresh = tokenFor($lateComer->workspace, $lateComer->user, canWrite: true)->plainText;
    call($fresh, 'POST', 'api/v1/invitations/accept', ['secret' => $late])->assertUnprocessable();
});

it('takes the secret from the body only', function () {
    $owner = actor();
    $secret = invite($owner, 'invited@example.test')->json('data.secret');
    $invited = actor(userAttributes: ['email' => 'invited@example.test']);

    call($invited->token, 'POST', "api/v1/invitations/accept?secret={$secret}")
        ->assertUnprocessable()->assertJsonValidationErrors(['secret']);
    call(null, 'POST', "api/v1/register?invitation={$secret}", ['name' => 'Someone', 'password' => 'a-long-enough-password'])
        ->assertForbidden();

    expect(everywhere('invitations')->whereNotNull('accepted_at')->count())->toBe(0);
});

it('registers a person without an account from an invitation, with its address and no workspace of their own', function () {
    $owner = actor();
    $secret = invite($owner, 'newcomer@example.test', 'editor')->json('data.secret');
    $workspaces = everywhere('workspaces')->count();

    $response = call(null, 'POST', 'api/v1/register', [
        'name' => 'New Comer',
        'password' => 'a-long-enough-password',
        'invitation' => $secret,
        // Ignored: the account takes the invited address and gets no workspace of its own.
        'email' => 'attacker@example.test',
        'workspace_name' => 'Mine',
    ])->assertCreated();

    $response->assertJsonPath('data.user.email', 'newcomer@example.test')
        ->assertJsonPath('data.workspace.id', $owner->workspace->id)
        ->assertJsonPath('data.workspace.role', 'editor');

    expect(everywhere('workspaces')->count())->toBe($workspaces)
        ->and(DB::table('users')->where('email', 'attacker@example.test')->exists())->toBeFalse();

    call($response->json('data.token'), 'GET', 'api/v1/me')->assertOk()->assertJsonCount(1, 'data.workspaces');

    // Used up.
    call(null, 'POST', 'api/v1/register', ['name' => 'Again', 'password' => 'a-long-enough-password', 'invitation' => $secret])
        ->assertUnprocessable()->assertJsonValidationErrors(['invitation']);
});

it('answers a bad invitation and an address that already has an account the same at register', function () {
    $owner = actor();
    User::factory()->create(['email' => 'has-account@example.test']);
    $secret = invite($owner, 'has-account@example.test')->json('data.secret');
    $body = ['name' => 'Someone', 'password' => 'a-long-enough-password'];

    $existing = call(null, 'POST', 'api/v1/register', $body + ['invitation' => $secret])->assertUnprocessable();
    $bad = call(null, 'POST', 'api/v1/register', $body + ['invitation' => 'fbi_'.str_repeat('z', 12).'_'.str_repeat('Z', 48)])->assertUnprocessable();
    $malformed = call(null, 'POST', 'api/v1/register', $body + ['invitation' => 'nonsense'])->assertUnprocessable();

    expect($existing->json())->toBe($bad->json())
        ->and($malformed->json())->toBe($bad->json())
        ->and(DB::table('users')->where('email', 'has-account@example.test')->count())->toBe(1);
});

it('keeps an invitation inside its workspace', function () {
    $owner = actor();
    $other = actor();
    $id = invite($owner, 'person@example.test')->json('data.id');

    call($other->token, 'GET', "api/v1/workspaces/{$other->workspace->id}/invitations")->assertOk()->assertJsonPath('data', []);
    call($other->token, 'DELETE', "api/v1/workspaces/{$other->workspace->id}/invitations/{$id}")->assertNotFound();
    call($other->token, 'DELETE', "api/v1/workspaces/{$owner->workspace->id}/invitations/{$id}")->assertNotFound();

    expect(everywhere('invitations')->where('id', $id)->value('revoked_at'))->toBeNull();
});
