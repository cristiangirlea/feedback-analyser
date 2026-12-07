<?php

use App\Enums\Role;
use App\Models\Workspace;

/**
 * Follows next_cursor to the end and returns every page's rows.
 *
 * @return list<list<array<string, mixed>>>
 */
function pagesOf(string $token, string $uri, int $perPage): array
{
    $pages = [];
    $cursor = null;

    do {
        $query = http_build_query(array_filter(['per_page' => $perPage, 'cursor' => $cursor]));
        $response = call($token, 'GET', "{$uri}?{$query}")->assertOk()->assertJsonPath('meta.per_page', $perPage);
        $pages[] = $response->json('data');
        $cursor = $response->json('meta.next_cursor');
    } while ($cursor !== null && count($pages) < 20);

    return $pages;
}

it('has named defaults for the page size and its maximum', function () {
    expect(config('lists'))->toBe(['default_page_size' => 50, 'max_page_size' => 200]);
});

it('pages every list in a stable order, without gaps or repeats', function (string $list, string $key, int $expected) {
    $owner = actor();
    foreach (range(1, 4) as $n) {
        actor(Role::Viewer, $owner->workspace);
        inviteTo($owner->workspace, "invited{$n}@example.test");
        joinWorkspace(Workspace::factory()->create(), $owner->user, Role::Viewer);
    }
    $uri = $list === 'workspaces' ? 'api/v1/workspaces' : "api/v1/workspaces/{$owner->workspace->id}/{$list}";

    $pages = pagesOf($owner->token, $uri, 2);
    $keys = array_column(array_merge(...$pages), $key);

    expect(array_map(count(...), $pages))->toBe(array_merge(array_fill(0, intdiv($expected, 2), 2), $expected % 2 ? [1] : []))
        ->and($keys)->toHaveCount($expected)
        ->and($keys)->toBe(array_values(array_unique($keys)));

    $sorted = $keys;
    sort($sorted);
    expect($keys)->toBe($sorted);
})->with([
    'members' => ['members', 'user_id', 5],
    'tokens' => ['tokens', 'id', 5],
    'invitations' => ['invitations', 'id', 4],
    'own workspaces' => ['workspaces', 'id', 5],
]);

it('bounds the page size, by default and at most', function () {
    config(['lists.default_page_size' => 3, 'lists.max_page_size' => 4]);
    $owner = actor();
    foreach (range(1, 6) as $n) {
        actor(Role::Viewer, $owner->workspace);
    }
    $uri = "api/v1/workspaces/{$owner->workspace->id}/members";

    call($owner->token, 'GET', $uri)->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('meta.per_page', 3);
    call($owner->token, 'GET', "{$uri}?per_page=4")->assertOk()->assertJsonCount(4, 'data');
    expect(call($owner->token, 'GET', $uri)->json('meta.next_cursor'))->toBeString();

    foreach (['5', '0', '-1', 'many', '1000000'] as $bad) {
        call($owner->token, 'GET', "{$uri}?per_page={$bad}")->assertUnprocessable()->assertJsonValidationErrors(['per_page']);
    }

    // The lists inside other answers are bounded as well.
    foreach (range(1, 6) as $n) {
        joinWorkspace(Workspace::factory()->create(), $owner->user, Role::Viewer);
    }
    call($owner->token, 'GET', 'api/v1/me')->assertOk()->assertJsonCount(4, 'data.workspaces');
});

it('answers a cursor that this list did not give out as a client error', function (Closure $forge) {
    $owner = actor();
    actor(Role::Viewer, $owner->workspace);
    joinWorkspace(Workspace::factory()->create(), $owner->user, Role::Viewer);
    $members = "api/v1/workspaces/{$owner->workspace->id}/members";
    $encode = fn (array $fields): string => base64_encode(json_encode($fields));
    $fromWorkspaces = call($owner->token, 'GET', 'api/v1/workspaces?per_page=1')->json('meta.next_cursor');

    $cursor = $forge($encode, $fromWorkspaces);

    call($owner->token, 'GET', "{$members}?".http_build_query(['cursor' => $cursor]))
        ->assertUnprocessable()->assertJsonValidationErrors(['cursor']);
})->with([
    'not a cursor at all' => [fn ($encode) => 'not-a-cursor'],
    'the ordering key left out' => [fn ($encode) => $encode(['_pointsToNextItems' => true])],
    'another key' => [fn ($encode) => $encode(['workspace_id' => 1, '_pointsToNextItems' => true])],
    'a cursor of another list' => [fn ($encode, $fromWorkspaces) => $fromWorkspaces],
    'an extra key' => [fn ($encode) => $encode(['id' => 1, 'role' => 'owner', '_pointsToNextItems' => true])],
    'a key that is not a number' => [fn ($encode) => $encode(['id' => ['x'], '_pointsToNextItems' => true])],
    'no direction' => [fn ($encode) => $encode(['id' => 1])],
]);

it('reads the cursor from the query string only', function () {
    $owner = actor();
    actor(Role::Viewer, $owner->workspace);
    $members = "api/v1/workspaces/{$owner->workspace->id}/members";
    $next = call($owner->token, 'GET', "{$members}?per_page=1")->json('meta.next_cursor');
    $first = call($owner->token, 'GET', "{$members}?per_page=1")->json('data.0.user_id');

    // A cursor in a JSON body is not the cursor: the answer is the first page, whatever it says.
    foreach ([$next, 'not-a-cursor'] as $inBody) {
        call($owner->token, 'GET', "{$members}?per_page=1", ['cursor' => $inBody])
            ->assertOk()->assertJsonPath('data.0.user_id', $first);
    }

    expect(call($owner->token, 'GET', "{$members}?per_page=1&cursor={$next}")->json('data.0.user_id'))->not->toBe($first);
});
