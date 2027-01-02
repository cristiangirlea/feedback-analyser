<?php

use App\Enums\Role;
use Database\Factories\UserFactory;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\HashSpy;

it('requires the exact name and the password of the token holder in the body', function () {
    $actor = actor(userAttributes: ['password' => Hash::make(str_repeat('a', 72))]);
    $url = "api/v1/workspaces/{$actor->workspace->id}";
    renameWorkspace($actor->workspace, 'Example');
    $valid = ['name' => 'Example', 'password' => str_repeat('a', 72)];
    config(['limits.auth.per_email_and_address' => 10]);
    $spy = HashSpy::install();

    foreach (['example', ' Example', 'Example '] as $name) {
        call($actor->token, 'DELETE', $url, ['name' => $name] + $valid)->assertUnprocessable()->assertJsonValidationErrors('name');
    }
    foreach ([UserFactory::PASSWORD, str_repeat('a', 73), "a\0b"] as $password) {
        call($actor->token, 'DELETE', $url, ['password' => $password] + $valid)->assertUnprocessable()->assertJsonValidationErrors('password');
    }
    // Only the three name mismatches and the wrong password need a hash check.
    expect($spy->checks)->toBe(4);
    call($actor->token, 'DELETE', $url.'?name=Example', ['password' => $valid['password']])->assertJsonValidationErrors('name');
    call($actor->token, 'DELETE', $url, $valid)->assertNoContent();
    call($actor->token, 'GET', 'api/v1/me')->assertUnauthorized();
    call(null, 'POST', 'api/v1/login', ['email' => $actor->user->email, 'password' => $valid['password']])->assertForbidden();
});

it('refuses a non-owner before either confirmation can be checked', function () {
    $owner = actor();
    $url = "api/v1/workspaces/{$owner->workspace->id}";
    $body = ['name' => $owner->workspace->name, 'password' => UserFactory::PASSWORD];
    $spy = HashSpy::install();
    foreach ([Role::Viewer, Role::Editor] as $role) {
        $actor = actor($role, $owner->workspace);
        $wrong = call($actor->token, 'DELETE', $url, [])->assertForbidden();
        call($actor->token, 'DELETE', $url, $body)->assertForbidden()->assertExactJson($wrong->json());
    }
    call(actor()->token, 'DELETE', $url, $body)->assertNotFound();
    expect($spy->checks)->toBe(0);
});

it('rechecks ownership after waiting for the workspace lock', function () {
    $owner = actor();
    actor(Role::Owner, $owner->workspace);
    $demoted = false;
    DB::listen(function (QueryExecuted $query) use ($owner, &$demoted) {
        if (! $demoted && str_contains($query->sql, 'from "workspaces"') && str_contains($query->sql, 'for update')) {
            $demoted = true;
            DB::table('memberships')->where('user_id', $owner->user->id)->update(['role' => 'editor']);
        }
    });
    call($owner->token, 'DELETE', "api/v1/workspaces/{$owner->workspace->id}", [
        'name' => $owner->workspace->name, 'password' => UserFactory::PASSWORD,
    ])->assertForbidden();
    expect($demoted)->toBeTrue();
});

it('charges the same sign-in budget even with a false email in the body', function (string $limit) {
    $owner = actor();
    config(["limits.auth.{$limit}" => 1, 'trustedproxy.proxies' => ['127.0.0.1']]);
    $url = "api/v1/workspaces/{$owner->workspace->id}";
    $body = ['name' => $owner->workspace->name, 'password' => 'wrong', 'email' => 'other@example.test'];
    call($owner->token, 'DELETE', $url, $body)->assertJsonValidationErrors('password');
    if ($limit === 'per_email') {
        $this->withHeader('X-Forwarded-For', '203.0.113.1');
    }
    $email = $limit === 'per_address' ? 'different@example.test' : $owner->user->email;
    call(null, 'POST', 'api/v1/login', ['email' => $email, 'password' => 'wrong'])->assertStatus(429);
    call($owner->token, 'DELETE', $url, ['password' => UserFactory::PASSWORD] + $body)->assertStatus(429);
})->with(['per_address', 'per_email', 'per_email_and_address']);
