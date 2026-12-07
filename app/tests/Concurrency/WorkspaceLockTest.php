<?php

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/*
 * As in LockingTest, a second connection stands for a request in flight. Here it plays one that
 * follows the full order: it holds the workspace row first, as every write of a membership or
 * an invitation does. The application must then wait at that row, with nothing in hand, and
 * decide only on what it reads once the other request has ended.
 */

beforeEach(function () {
    $this->artisan('migrate', ['--database' => 'migration'])->assertSuccessful();

    config(['database.connections.second' => config('database.connections.pgsql')]);
    TestCase::assertTestDatabase(TestCase::connectedDatabase($this->app, 'second'));
    $this->other = DB::connection('second');
    DB::statement("set lock_timeout = '400ms'");

    $this->holdWorkspace = function (int $workspaceId): void {
        enterWorkspace($this->other, $workspaceId);
        $this->other->beginTransaction();
        $this->other->select('select id from workspaces where id = ? for update', [$workspaceId]);
    };
});

afterEach(function () {
    while ($this->other->transactionLevel() > 0) {
        $this->other->rollBack();
    }

    asOwner()->statement('truncate table users, workspaces restart identity cascade');
    DB::disconnect('second');
});

it('makes a removal wait for an acceptance in flight, then see the new member', function (string $ending) {
    $owner = actor();
    $person = actor(userAttributes: ['email' => 'person@example.test']);
    $workspace = $owner->workspace->id;
    $remove = fn () => call($owner->token, 'DELETE', "api/v1/workspaces/{$workspace}/members/{$person->user->id}");

    // The acceptance: workspace row locked, membership inserted, nothing committed.
    ($this->holdWorkspace)($workspace);
    $this->other->insert('insert into memberships (workspace_id, user_id, role, created_at, updated_at) values (?, ?, ?, now(), now())', [$workspace, $person->user->id, 'editor']);

    $locks = [];
    DB::listen(function (QueryExecuted $query) use (&$locks): void {
        if (preg_match('/^select .* from "(workspaces|memberships|api_tokens|invitations)".* for update$/', $query->sql, $match) === 1) {
            $locks[] = $match[1];
        }
    });

    // The removal cannot see that membership yet. It must not answer "not found" on a stale
    // look, nor take any lock before the workspace's: it waits there, holding nothing.
    $remove()->assertStatus(503)->assertHeader('Retry-After');
    expect($locks)->toBe([]);

    if ($ending === 'the acceptance commits') {
        $this->other->commit();
        $remove()->assertNoContent();
        expect(everywhere('memberships')->where('workspace_id', $workspace)->pluck('user_id')->all())->toBe([$owner->user->id]);
    } else {
        $this->other->rollBack();
        $remove()->assertNotFound();
    }

    // Workspace, then the memberships in one query, then the token: never a membership later.
    expect(array_slice($locks, 0, 3))->toBe(['workspaces', 'memberships', 'api_tokens'])
        ->and(array_count_values($locks)['memberships'])->toBe(1);
})->with(['the acceptance commits', 'the acceptance is abandoned']);

it('makes a role change wait for an acceptance in flight in the same way', function () {
    $owner = actor();
    $person = actor(userAttributes: ['email' => 'person@example.test']);
    $workspace = $owner->workspace->id;
    $promote = fn () => call($owner->token, 'PATCH', "api/v1/workspaces/{$workspace}/members/{$person->user->id}", ['role' => 'owner']);

    ($this->holdWorkspace)($workspace);
    $this->other->insert('insert into memberships (workspace_id, user_id, role, created_at, updated_at) values (?, ?, ?, now(), now())', [$workspace, $person->user->id, 'viewer']);

    $promote()->assertStatus(503);
    $this->other->commit();
    $promote()->assertOk()->assertJsonPath('data.role', 'owner');
});

it('never lets a reissue and a registration with the same invitation both succeed', function () {
    $owner = actor();
    $workspace = $owner->workspace->id;
    $first = inviteTo($owner->workspace, 'newcomer@example.test');
    $reissue = fn () => call($owner->token, 'POST', "api/v1/workspaces/{$workspace}/members", ['email' => 'newcomer@example.test', 'role' => 'owner']);

    // The registration with that secret: workspace row locked, account and membership written, invitation used.
    ($this->holdWorkspace)($workspace);
    $this->other->insert('insert into users (name, email, password, created_at, updated_at) values (?, ?, ?, now(), now())', ['New Comer', 'newcomer@example.test', 'not-a-real-hash']);
    $userId = $this->other->selectOne('select id from users where email = ?', ['newcomer@example.test'])->id;
    $this->other->insert('insert into memberships (workspace_id, user_id, role, created_at, updated_at) values (?, ?, ?, now(), now())', [$workspace, $userId, 'editor']);
    $this->other->update('update invitations set accepted_at = now() where id = ?', [$first['invitation']->id]);

    // If the reissue asked "does this address have an account?" before waiting, it would hear "no"
    // and keep that answer. So the registration lands the moment that question is asked.
    $askedEarly = false;
    DB::listen(function (QueryExecuted $query) use (&$askedEarly): void {
        if (! $askedEarly && str_contains($query->sql, 'from "users" where "email"') && $this->other->transactionLevel() > 0) {
            $askedEarly = true;
            $this->other->commit();
        }
    });

    $reissue()->assertStatus(503);
    expect($askedEarly)->toBeFalse();

    $this->other->commit();

    // Asked under the lock, the answer is the true one: the address is a member now.
    $reissue()->assertUnprocessable()->assertJsonValidationErrors(['email']);
    expect(everywhere('invitations')->where('workspace_id', $workspace)->whereNull('accepted_at')->whereNull('revoked_at')->count())->toBe(0)
        ->and(everywhere('memberships')->where('workspace_id', $workspace)->count())->toBe(2);
});

it('refuses a registration or an acceptance whose invitation was replaced while it waited', function () {
    $owner = actor();
    $person = actor(userAttributes: ['email' => 'person@example.test']);
    $workspace = $owner->workspace->id;
    $forNewcomer = inviteTo($owner->workspace, 'newcomer@example.test');
    $forPerson = inviteTo($owner->workspace, 'person@example.test');
    $register = fn () => call(null, 'POST', 'api/v1/register', ['name' => 'New Comer', 'password' => 'a-long-enough-password', 'invitation' => $forNewcomer['plainText']]);
    $accept = fn () => call($person->token, 'POST', 'api/v1/invitations/accept', ['secret' => $forPerson['plainText']]);

    // The reissue: workspace row locked, both old secrets revoked, not yet committed.
    ($this->holdWorkspace)($workspace);
    $this->other->update('update invitations set revoked_at = now() where workspace_id = ?', [$workspace]);

    // Each read its invitation as pending; each waits, then reads it again under the lock.
    $register()->assertStatus(503);
    $accept()->assertStatus(503);
    $this->other->commit();
    $register()->assertUnprocessable()->assertJsonValidationErrors(['invitation']);
    $accept()->assertUnprocessable()->assertJsonValidationErrors(['secret']);

    expect(DB::table('users')->where('email', 'newcomer@example.test')->exists())->toBeFalse()
        ->and(everywhere('memberships')->where('workspace_id', $workspace)->count())->toBe(1);
});
