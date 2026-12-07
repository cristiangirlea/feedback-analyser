<?php

use App\Enums\Role;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ApiTokens;
use App\Services\Invitations;
use App\Services\IssuedToken;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature', 'Unit');

// These tests commit on two connections, so they clean up themselves instead of rolling back.
pest()->extend(TestCase::class)->in('Concurrency');

// The routes that take no token. Every other registered route must refuse a request without one.
const PUBLIC_ROUTES = [
    'GET healthz',
    'GET readyz',
    'POST api/v1/register',
    'POST api/v1/login',
    // With a password instead of a token, for an account that has no workspace left to sign in to.
    'POST api/v1/invitations/accept',
];

/**
 * Every route the router knows, as "METHOD uri", so a new one cannot be missed.
 * HEAD is left out only where it shadows a GET; a route that answers HEAD alone stays in.
 *
 * @return list<string>
 */
function registeredRoutes(): array
{
    return collect(Route::getRoutes()->getRoutes())
        ->flatMap(function (RoutingRoute $route): array {
            $methods = $route->methods();
            $methods = in_array('GET', $methods, true) ? array_diff($methods, ['HEAD']) : $methods;

            return array_map(fn (string $method): string => $method.' '.$route->uri(), array_values($methods));
        })
        ->sort()
        ->values()
        ->all();
}

function joinWorkspace(Workspace $workspace, User $user, Role $role): Membership
{
    return app(WorkspaceContext::class)->run(
        $workspace->id,
        fn (): Membership => Membership::query()->create(['user_id' => $user->id, 'role' => $role]),
    );
}

function tokenFor(Workspace $workspace, User $user, string $name = 'test token', ?DateTimeInterface $expiresAt = null): IssuedToken
{
    return app(WorkspaceContext::class)->run(
        $workspace->id,
        fn (): IssuedToken => app(ApiTokens::class)->issue($user, $name, $expiresAt),
    );
}

/**
 * @return array{invitation: Invitation, plainText: string}
 */
function inviteTo(Workspace $workspace, string $email, Role $role = Role::Editor): array
{
    return app(WorkspaceContext::class)->run(
        $workspace->id,
        fn (): array => app(Invitations::class)->issue($email, $role),
    );
}

/**
 * A person with a role in a workspace (a new one unless given) and a token for it.
 *
 * @param  array<string, mixed>  $userAttributes
 * @return object{user: User, workspace: Workspace, token: string, tokenId: int, prefix: string}
 */
function actor(Role $role = Role::Owner, ?Workspace $workspace = null, array $userAttributes = [], string $tokenName = 'test token'): object
{
    $workspace ??= Workspace::factory()->create();
    $user = User::factory()->create($userAttributes);
    joinWorkspace($workspace, $user, $role);
    $issued = tokenFor($workspace, $user, $tokenName);

    return (object) [
        'user' => $user,
        'workspace' => $workspace,
        'token' => $issued->plainText,
        'tokenId' => $issued->token->id,
        'prefix' => $issued->token->prefix,
    ];
}

/**
 * One JSON request, with the given token or with none at all.
 *
 * @param  array<string, mixed>  $body
 */
function call(?string $token, string $method, string $uri, array $body = []): TestResponse
{
    $test = test();
    $test = $token === null ? $test->withoutToken() : $test->withToken($token);

    return $test->json($method, '/'.ltrim($uri, '/'), $body);
}
