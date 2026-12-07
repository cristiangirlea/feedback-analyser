<?php

use App\Enums\Role;
use Database\Factories\UserFactory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/*
 * Two database connections stand for two requests in flight. The second connection holds a
 * transaction open with one uncommitted change, and so holds only the lock no request could
 * avoid: the row it changed. The application, on the first connection, must then wait for it.
 * A short lock timeout turns "waits" into an answer the test can see (503, try again): a write
 * that went ahead on what it read earlier would answer 200 or 204 and fail the test.
 */

beforeEach(function () {
    $this->artisan('migrate', ['--database' => 'migration'])->assertSuccessful();

    config(['database.connections.second' => config('database.connections.pgsql')]);
    // These tests commit and truncate through this connection too, so it is checked like the first.
    TestCase::assertTestDatabase(TestCase::connectedDatabase($this->app, 'second'));
    $this->other = DB::connection('second');
    DB::statement("set lock_timeout = '400ms'");
});

afterEach(function () {
    while ($this->other->transactionLevel() > 0) {
        $this->other->rollBack();
    }

    // Nothing here is rolled back for us, so the rows are removed for the tests that follow.
    asOwner()->statement('truncate table users, workspaces restart identity cascade');
    DB::disconnect('second');
});

it('keeps one owner when two owners step down at the same moment', function () {
    $first = actor();
    $second = actor(Role::Owner, $first->workspace);
    $workspace = $first->workspace->id;
    $stepDown = fn () => call($first->token, 'PATCH', "api/v1/workspaces/{$workspace}/members/{$first->user->id}", ['role' => 'viewer']);

    // The second owner's demotion is in flight: written, not yet committed.
    enterWorkspace($this->other, $workspace);
    $this->other->beginTransaction();
    $this->other->update('update memberships set role = ? where workspace_id = ? and user_id = ?', ['viewer', $workspace, $second->user->id]);

    // The first owner's own demotion still sees two owners, so it must wait rather than proceed.
    $stepDown()->assertStatus(503)->assertHeader('Retry-After');
    expect(everywhere('memberships')->where('user_id', $first->user->id)->value('role'))->toBe('owner');

    $this->other->commit();

    // Now it sees the truth: it is the last owner.
    $stepDown()->assertStatus(409);
    expect(everywhere('memberships')->where('workspace_id', $workspace)->where('role', 'owner')->count())->toBe(1);
});

it('keeps one owner when one is removed while the other steps down', function () {
    $first = actor();
    $second = actor(Role::Owner, $first->workspace);
    $workspace = $first->workspace->id;
    $remove = fn () => call($first->token, 'DELETE', "api/v1/workspaces/{$workspace}/members/{$second->user->id}");

    // The first owner's own demotion is in flight on the other connection.
    enterWorkspace($this->other, $workspace);
    $this->other->beginTransaction();
    $this->other->update('update memberships set role = ? where workspace_id = ? and user_id = ?', ['viewer', $workspace, $first->user->id]);

    $remove()->assertStatus(503);
    $this->other->commit();

    // The caller is a viewer by now: the removal is refused, and the workspace keeps its owner.
    $remove()->assertForbidden();
    expect(everywhere('memberships')->where('workspace_id', $workspace)->where('role', 'owner')->pluck('user_id')->all())->toBe([$second->user->id]);
});

it('checks the role under the lock, so a write cannot commit after its caller was demoted', function () {
    $caller = actor();
    $other = actor(Role::Owner, $caller->workspace);
    $target = actor(Role::Viewer, $caller->workspace);
    $pending = inviteTo($caller->workspace, 'pending@example.test');
    $workspace = $caller->workspace->id;
    $base = "api/v1/workspaces/{$workspace}";

    $writes = [
        'rename' => fn () => call($caller->token, 'PATCH', $base, ['name' => 'Renamed Too Late']),
        'invite' => fn () => call($caller->token, 'POST', "{$base}/members", ['email' => 'late@example.test', 'role' => 'owner']),
        'change a role' => fn () => call($caller->token, 'PATCH', "{$base}/members/{$target->user->id}", ['role' => 'owner']),
        'remove a member' => fn () => call($caller->token, 'DELETE', "{$base}/members/{$target->user->id}"),
        'revoke an invitation' => fn () => call($caller->token, 'DELETE', "{$base}/invitations/{$pending['invitation']->id}"),
        'create a token' => fn () => call($caller->token, 'POST', "{$base}/tokens", ['name' => 'too late']),
        'revoke another token' => fn () => call($caller->token, 'DELETE', "{$base}/tokens/{$target->tokenId}"),
    ];
    $state = fn (): array => [
        everywhere('workspaces')->where('id', $workspace)->value('name'),
        everywhere('memberships')->where('workspace_id', $workspace)->orderBy('id')->pluck('role', 'user_id')->all(),
        everywhere('invitations')->where('workspace_id', $workspace)->orderBy('id')->get(['email', 'revoked_at'])->map(fn ($row) => (array) $row)->all(),
        everywhere('api_tokens')->where('workspace_id', $workspace)->orderBy('id')->get(['name', 'revoked_at'])->map(fn ($row) => (array) $row)->all(),
    ];
    $before = $state();

    // The other owner demotes the caller; the change is written but not committed yet.
    enterWorkspace($this->other, $workspace);
    $this->other->beginTransaction();
    $this->other->update('update memberships set role = ? where workspace_id = ? and user_id = ?', ['viewer', $workspace, $caller->user->id]);

    // Each owner-only write waits for that outcome instead of acting on the role it read earlier.
    foreach ($writes as $name => $write) {
        expect($write()->status())->toBe(503, "{$name} did not wait for the demotion in flight");
    }

    $this->other->commit();
    $after = $before;
    $after[1][$caller->user->id] = 'viewer';

    foreach ($writes as $name => $write) {
        expect($write()->status())->toBe(403, "{$name} went through for a demoted caller");
    }

    expect($state())->toBe($after);
});

it('issues no token while the person\'s removal is in flight, and none once it has committed', function () {
    $owner = actor();
    $member = actor(Role::Editor, $owner->workspace, ['email' => 'member@example.test']);
    $workspace = $owner->workspace->id;
    $signIn = fn () => call(null, 'POST', 'api/v1/login', ['email' => 'member@example.test', 'password' => UserFactory::PASSWORD]);
    $tokens = fn (): int => everywhere('api_tokens')->where('user_id', $member->user->id)->count();

    // The removal has deleted the membership, and is about to revoke the tokens it can see.
    enterWorkspace($this->other, $workspace);
    $this->other->beginTransaction();
    $this->other->delete('delete from memberships where workspace_id = ? and user_id = ?', [$workspace, $member->user->id]);

    // A token issued now would be missed by that revocation, so issuing waits.
    expect(fn () => tokenFor($owner->workspace, $member->user))->toThrow(QueryException::class, 'lock timeout');
    $signIn()->assertStatus(503);
    expect($tokens())->toBe(1);

    $this->other->update('update api_tokens set revoked_at = now() where workspace_id = ? and user_id = ?', [$workspace, $member->user->id]);
    $this->other->commit();

    expect(fn () => tokenFor($owner->workspace, $member->user))->toThrow(AuthorizationException::class);
    $signIn()->assertForbidden();
    expect($tokens())->toBe(1)
        ->and(everywhere('api_tokens')->where('user_id', $member->user->id)->whereNull('revoked_at')->count())->toBe(0);
});

it('holds no membership row while it waits for one, so two writes cannot wait on each other', function () {
    // The founding owner, whose row has the lower id, is a viewer by now; the later member owns the workspace.
    $founder = actor();
    $owner = actor(Role::Owner, $founder->workspace);
    everywhere('memberships')->where('user_id', $founder->user->id)->update(['role' => 'viewer']);
    $workspace = $founder->workspace->id;
    $founderRow = everywhere('memberships')->where('user_id', $founder->user->id)->value('id');
    $ownerRow = everywhere('memberships')->where('user_id', $owner->user->id)->value('id');
    expect($founderRow)->toBeLessThan($ownerRow);

    // The founder's own write is in flight: it has its own row, the first in id order, and wants the owner's next.
    enterWorkspace($this->other, $workspace);
    $this->other->beginTransaction();
    $this->other->select('select id from memberships where id = ? for update', [$founderRow]);

    // Meanwhile the owner removes the founder. Whenever this request gets a membership lock,
    // the other side tries the owner's row: if that is taken, the two would wait on each other.
    $heldWhileWaiting = [];
    DB::listen(function (QueryExecuted $query) use (&$heldWhileWaiting, $ownerRow): void {
        if (str_contains($query->sql, 'from "memberships"') && str_contains($query->sql, 'for update')) {
            $free = $this->other->select('select id from memberships where id = ? for update skip locked', [$ownerRow]);
            $heldWhileWaiting[] = $free === [] ? 'the owner row was held' : 'free';
        }
    });

    $remove = fn () => call($owner->token, 'DELETE', "api/v1/workspaces/{$workspace}/members/{$founder->user->id}");

    // It waits for the first row it needs with nothing in hand, and says so instead of failing.
    $remove()->assertStatus(503)->assertHeader('Retry-After', '1')->assertExactJson(['message' => 'The request collided with another one. Try again.']);
    expect($heldWhileWaiting)->toBe([]);

    $this->other->rollBack();
    $remove()->assertNoContent();
    expect(everywhere('memberships')->where('workspace_id', $workspace)->pluck('user_id')->all())->toBe([$owner->user->id]);
});

it('serialises accepting an invitation with the removal of that person', function () {
    $owner = actor();
    $person = actor(userAttributes: ['email' => 'person@example.test']);
    $invitation = inviteTo($owner->workspace, 'person@example.test', Role::Owner);
    $workspace = $owner->workspace->id;
    $accept = fn () => call($person->token, 'POST', 'api/v1/invitations/accept', ['secret' => $invitation['plainText']]);

    // A write of that workspace is in flight (a removal, say): it has changed an owner row and not committed.
    enterWorkspace($this->other, $workspace);
    $this->other->beginTransaction();
    $this->other->update('update memberships set updated_at = now() where workspace_id = ? and user_id = ?', [$workspace, $owner->user->id]);
    $this->other->update('update invitations set revoked_at = now() where id = ?', [$invitation['invitation']->id]);

    // Accepting waits for it instead of joining on what it read before.
    $accept()->assertStatus(503);
    expect(everywhere('memberships')->where('workspace_id', $workspace)->count())->toBe(1);

    $this->other->commit();
    $accept()->assertUnprocessable();
    expect(everywhere('memberships')->where('workspace_id', $workspace)->count())->toBe(1);
});
