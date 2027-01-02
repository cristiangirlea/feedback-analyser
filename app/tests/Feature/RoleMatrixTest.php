<?php

use App\Enums\Role;

require_once __DIR__.'/../Support/tools.php';

/**
 * Each role on each protected endpoint. A case names its route, so the last
 * test can prove that no protected route is missing from the matrix.
 *
 * Statuses are listed as [owner, editor, viewer].
 */
function roleMatrix(): array
{
    return [
        'list MCP tools' => ['POST api/v1/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], [200, 200, 200]],
        'sign out' => ['POST api/v1/logout', [], [204, 204, 204]],
        'current user' => ['GET api/v1/me', [], [200, 200, 200]],
        'list own workspaces' => ['GET api/v1/workspaces', [], [200, 200, 200]],
        'create a workspace' => ['POST api/v1/workspaces', ['name' => 'Another One'], [201, 201, 201]],
        'accept an invitation' => ['POST api/v1/invitations/accept', ['secret' => '{secret}'], [200, 200, 200]],
        'show the workspace' => ['GET api/v1/workspaces/{workspace}', [], [200, 200, 200]],
        'export the workspace' => ['GET api/v1/workspaces/{workspace}/export', [], [200, 403, 403]],
        'erase the workspace' => ['DELETE api/v1/workspaces/{workspace}', [], [422, 403, 403]],
        'preview retention' => ['GET api/v1/workspaces/{workspace}/retention/preview', [], [200, 403, 403]],
        'change retention' => ['PATCH api/v1/workspaces/{workspace}', ['retention_months' => 1], [200, 403, 403]],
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
        'list sources' => ['GET api/v1/workspaces/{workspace}/sources', [], [200, 200, 200]],
        'create a source' => ['POST api/v1/workspaces/{workspace}/sources', ['name' => 'Survey'], [201, 201, 403]],
        'show a source' => ['GET api/v1/workspaces/{workspace}/sources/{source}', [], [200, 200, 200]],
        'rename a source' => ['PATCH api/v1/workspaces/{workspace}/sources/{source}', ['name' => 'Renamed'], [200, 200, 403]],
        'delete a source' => ['DELETE api/v1/workspaces/{workspace}/sources/{source}', [], [204, 403, 403]],
        'list imports' => ['GET api/v1/workspaces/{workspace}/sources/{source}/imports', [], [200, 200, 200]],
        'upload a file' => ['POST api/v1/workspaces/{workspace}/sources/{source}/imports', ['file' => '{file}'], [201, 201, 403]],
        'show an import' => ['GET api/v1/workspaces/{workspace}/imports/{import}', [], [200, 200, 200]],
        'preview an upload' => ['GET api/v1/workspaces/{workspace}/imports/{import}/preview', [], [200, 200, 403]],
        'start an import' => ['POST api/v1/workspaces/{workspace}/imports/{import}/start', ['column_mapping' => ['text' => 'comment']], [202, 202, 403]],
        // Nothing holds this import: one who may manage sources is told so, a viewer is refused first.
        'skip a held row' => ['POST api/v1/workspaces/{workspace}/imports/{import}/skip', ['hold' => '00000000-0000-4000-8000-000000000000'], [409, 409, 403]],
        'resume a held import' => ['POST api/v1/workspaces/{workspace}/imports/{import}/resume', ['hold' => '00000000-0000-4000-8000-000000000000'], [409, 409, 403]],
        'list bad rows' => ['GET api/v1/workspaces/{workspace}/imports/{import}/rows', [], [200, 200, 200]],
        'start investigation' => ['POST api/v1/workspaces/{workspace}/themes/{theme}/investigations', [], [201, 201, 403]],
        'list investigations' => ['GET api/v1/workspaces/{workspace}/investigations', [], [200, 200, 200]],
        'show investigation' => ['GET api/v1/workspaces/{workspace}/investigations/{investigation}', [], [200, 200, 200]],
        'edit draft' => ['PATCH api/v1/workspaces/{workspace}/investigations/{investigation}/draft', ['revision' => 1, 'type' => 'help_article'], [200, 200, 403]],
        'approve draft' => ['POST api/v1/workspaces/{workspace}/investigations/{investigation}/approve', ['revision' => 1], [200, 200, 403]],
        'reject draft' => ['POST api/v1/workspaces/{workspace}/investigations/{investigation}/reject', ['revision' => 1], [200, 200, 403]],
        'export investigation' => ['GET api/v1/workspaces/{workspace}/investigations/{investigation}/export', [], [200, 200, 200]],
        'list alerts' => ['GET api/v1/workspaces/{workspace}/alerts', [], [200, 200, 200]],
        'show trend' => ['GET api/v1/workspaces/{workspace}/themes/{theme}/trend', [], [200, 200, 200]],
        'read board' => ['GET api/v1/workspaces/{workspace}/themes/board', [], [200, 200, 200]],
        'list themes' => ['GET api/v1/workspaces/{workspace}/themes', [], [200, 200, 200]],
        'show theme' => ['GET api/v1/workspaces/{workspace}/themes/{theme}', [], [200, 200, 200]],
        'show segments' => ['GET api/v1/workspaces/{workspace}/themes/{theme}/segments', [], [200, 200, 200]],
        'preview split' => ['GET api/v1/workspaces/{workspace}/themes/{theme}/split', [], [200, 200, 200]],
        'accept theme' => ['POST api/v1/workspaces/{workspace}/themes/{theme}/accept', [], [200, 200, 403]],
        'archive theme' => ['POST api/v1/workspaces/{workspace}/themes/{theme}/archive', [], [200, 200, 403]],
        'rename theme' => ['POST api/v1/workspaces/{workspace}/themes/{theme}/rename', [], [200, 200, 403]],
        'merge theme' => ['POST api/v1/workspaces/{workspace}/themes/{theme}/merge', [], [200, 200, 403]],
        'split theme' => ['POST api/v1/workspaces/{workspace}/themes/{theme}/split', [], [200, 200, 403]],
        'move theme' => ['POST api/v1/workspaces/{workspace}/themes/{theme}/move', [], [200, 200, 403]],
        // A blank question reaches validation after the role check, inside this test's transaction.
        'ask a question' => ['POST api/v1/workspaces/{workspace}/questions', ['question' => ' '], [422, 422, 403]],
        'list questions' => ['GET api/v1/workspaces/{workspace}/questions', [], [200, 200, 200]],
        'read question' => ['GET api/v1/workspaces/{workspace}/questions/{question}', [], [200, 200, 200]],
        'rate question' => ['PUT api/v1/workspaces/{workspace}/questions/{question}/feedback', ['feedback' => 'up'], [200, 200, 403]],
        'list comments' => ['GET api/v1/workspaces/{workspace}/comments', [], [200, 200, 200]],
        'show a comment' => ['GET api/v1/workspaces/{workspace}/comments/{comment}', [], [200, 200, 200]],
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
    $source = sourceIn($workspace);
    $import = upload($founder, $source, "comment\nAlready here\n")->assertCreated()->json('data.id');
    $comment = commentIn($workspace, $source, 'Already masked for [PERSON]', [[19, 27, 'PERSON']]);

    // An invitation from another workspace, addressed to the actor.
    $elsewhere = actor(Role::Owner);
    $forActor = inviteTo($elsewhere->workspace, $actor->user->email);

    [$method, $template] = explode(' ', $route);
    if (str_contains($template, '{theme}') || str_contains($template, '{investigation}')) {
        stubBridge();
        $writes = themeWriteCases($founder);
        $theme = explode('/', $writes['accept theme'][1])[5];
        if (str_contains($template, '{investigation}')) {
            $run = reviewFixture($founder, (int) $theme, str_ends_with($template, '/export') ? 'approved' : 'awaiting_approval');
        }
        foreach ($writes as [, $path, $fields]) {
            if (str_ends_with($template, '/'.basename($path))) {
                $body = $fields;
            }
        }
    }
    if (str_contains($template, '{question}')) {
        $question = questionIn($workspace);
    }
    $uri = strtr($template, [
        '{question}' => (string) ($question ?? ''),
        '{investigation}' => (string) ($run ?? ''),
        '{theme}' => $theme ?? '',
        '{workspace}' => (string) $workspace->id,
        '{user}' => (string) $target->user->id,
        '{token}' => (string) ($ownToken ? $actor->tokenId : $target->tokenId),
        '{invitation}' => (string) $pending['invitation']->id,
        '{source}' => (string) $source->id,
        '{import}' => (string) $import,
        '{comment}' => (string) $comment->id,
    ]);
    $body = array_map(fn ($value) => match ($value) {
        '{secret}' => $forActor['plainText'],
        '{file}' => uploadOf("comment\nA new file\n"),
        default => $value,
    }, $body);

    if (str_ends_with($uri, '/retention/preview')) {
        $uri .= '?months=1';
    }
    $reader = tokenFor($workspace, $actor->user);
    $read = ($method === 'GET' && $template !== 'api/v1/workspaces/{workspace}/export') || $route === 'POST api/v1/mcp';
    $restricted = call($reader->plainText, $method, $uri, $body)->assertStatus($read ? $expected : 403);
    if (! $read) {
        $restricted->assertExactJson(['message' => 'This token can only read.']);
    }

    $response = call($actor->token, $method, $uri, $body)->assertStatus($expected);
    if ($method === 'GET' && str_ends_with($template, '/split')) {
        $response->assertJsonPath('data.part_count', 2);
    }
})->with($cases);

it('has a case for every protected route', function () {
    $covered = array_values(array_unique(array_column(roleMatrix(), 0)));
    sort($covered);

    // The accept route is public for its password form; its token form is a protected route like the rest.
    $protected = array_diff(registeredRoutes(), TOOL_ROUTES, array_diff(PUBLIC_ROUTES, ['POST api/v1/invitations/accept']));

    expect($covered)->toBe(array_values($protected));
});
