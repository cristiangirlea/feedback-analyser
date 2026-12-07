<?php

use App\Enums\Role;

/**
 * Each role on each protected endpoint. A case names its route, so the last
 * test can prove that no protected route is missing from the matrix.
 *
 * Statuses are listed as [owner, editor, viewer].
 */
function roleMatrix(): array
{
    return [
        'sign out' => ['POST api/v1/logout', [], [204, 204, 204]],
        'current user' => ['GET api/v1/me', [], [200, 200, 200]],
        'list own workspaces' => ['GET api/v1/workspaces', [], [200, 200, 200]],
        'create a workspace' => ['POST api/v1/workspaces', ['name' => 'Another One'], [201, 201, 201]],
        'accept an invitation' => ['POST api/v1/invitations/accept', ['secret' => '{secret}'], [200, 200, 200]],
        'show the workspace' => ['GET api/v1/workspaces/{workspace}', [], [200, 200, 200]],
        'rename the workspace' => ['PATCH api/v1/workspaces/{workspace}', ['name' => 'Renamed'], [200, 403, 403]],
        'list members' => ['GET api/v1/workspaces/{workspace}/members', [], [200, 200, 200]],
        'invite a member' => ['POST api/v1/workspaces/{workspace}/members', ['email' => 'outsider@example.test', 'role' => 'viewer'], [201, 403, 403]],
        'change a role' => ['PATCH api/v1/workspaces/{workspace}/members/{user}', ['role' => 'editor'], [200, 403, 403]],
        'remove a member' => ['DELETE api/v1/workspaces/{workspace}/members/{user}', [], [204, 403, 403]],
        'list invitations' => ['GET api/v1/workspaces/{workspace}/invitations', [], [200, 403, 403]],
        'revoke an invitation' => ['DELETE api/v1/workspaces/{workspace}/invitations/{invitation}', [], [204, 403, 403]],
        'list tokens' => ['GET api/v1/workspaces/{workspace}/tokens', [], [200, 200, 200]],
        'create a token' => ['POST api/v1/workspaces/{workspace}/tokens', ['name' => 'mine'], [201, 403, 403]],
        'revoke own token' => ['DELETE api/v1/workspaces/{workspace}/tokens/{token}', [], [204, 204, 204], 'own'],
        'revoke another person\'s token' => ['DELETE api/v1/workspaces/{workspace}/tokens/{token}', [], [204, 403, 403]],
    ];
}

$cases = [];
foreach (roleMatrix() as $label => $case) {
    foreach ([Role::Owner, Role::Editor, Role::Viewer] as $index => $role) {
        $cases["{$role->value}: {$label}"] = [$role, $case[0], $case[1], $case[2][$index], ($case[3] ?? 'other') === 'own'];
    }
}

it('gives each role exactly what it may do', function (Role $role, string $route, array $body, int $expected, bool $ownToken) {
    // A founder keeps the workspace owned, so the last-owner rule never decides a case.
    $founder = actor(Role::Owner);
    $workspace = $founder->workspace;
    $actor = actor($role, $workspace);
    $target = actor(Role::Viewer, $workspace);
    $pending = inviteTo($workspace, 'pending@example.test');

    // An invitation from another workspace, addressed to the actor.
    $elsewhere = actor(Role::Owner);
    $forActor = inviteTo($elsewhere->workspace, $actor->user->email);

    [$method, $template] = explode(' ', $route);
    $uri = strtr($template, [
        '{workspace}' => (string) $workspace->id,
        '{user}' => (string) $target->user->id,
        '{token}' => (string) ($ownToken ? $actor->tokenId : $target->tokenId),
        '{invitation}' => (string) $pending['invitation']->id,
    ]);
    $body = array_map(fn ($value) => $value === '{secret}' ? $forActor['plainText'] : $value, $body);

    call($actor->token, $method, $uri, $body)->assertStatus($expected);
})->with($cases);

it('has a case for every protected route', function () {
    $covered = array_values(array_unique(array_column(roleMatrix(), 0)));
    sort($covered);

    // The accept route is public for its password form; its token form is a protected route like the rest.
    $protected = array_diff(registeredRoutes(), array_diff(PUBLIC_ROUTES, ['POST api/v1/invitations/accept']));

    expect($covered)->toBe(array_values($protected));
});
