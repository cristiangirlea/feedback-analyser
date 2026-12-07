<?php

use App\Enums\Role;
use App\Exceptions\WorkspaceContextException;
use App\Models\ApiToken;
use App\Models\Membership;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Artisan;

final class CountRowsJob implements ShouldQueue
{
    use Dispatchable;

    /** @var array<string, int> */
    public static array $seen = [];

    public function __construct(private readonly ?int $workspaceId) {}

    public function handle(WorkspaceContext $context): void
    {
        $count = fn (): array => ['memberships' => Membership::query()->count(), 'tokens' => ApiToken::query()->count()];

        self::$seen = $this->workspaceId === null ? $count() : $context->run($this->workspaceId, $count);
    }
}

final class FailingJob implements ShouldQueue
{
    use Dispatchable;

    public function handle(): void
    {
        throw new RuntimeException('the job failed');
    }
}

// The first layer alone: the database shows and takes every row here, so only the query scope is in the way.
beforeEach(function () {
    withoutDatabasePolicies();

    $this->first = actor();
    actor(Role::Editor, $this->first->workspace);
    $this->second = actor();
    $this->context = app(WorkspaceContext::class);
});

it('returns no rows of a scoped model when no workspace is set', function () {
    expect($this->context->id())->toBeNull()
        ->and(Membership::query()->count())->toBe(0)
        ->and(Membership::query()->get())->toBeEmpty()
        ->and(ApiToken::query()->find($this->first->tokenId))->toBeNull()
        ->and(Membership::query()->where('user_id', $this->first->user->id)->exists())->toBeFalse()
        ->and(Membership::query()->orWhereNotNull('id')->count())->toBe(0);
});

it('returns only the rows of the workspace that is set', function () {
    $this->context->set($this->first->workspace->id);
    expect(Membership::query()->count())->toBe(2)
        ->and(ApiToken::query()->pluck('workspace_id')->unique()->all())->toBe([$this->first->workspace->id])
        ->and(ApiToken::query()->find($this->second->tokenId))->toBeNull();

    $this->context->set($this->second->workspace->id);
    expect(Membership::query()->count())->toBe(1)
        ->and(ApiToken::query()->find($this->second->tokenId))->not->toBeNull();

    $this->context->clear();
    expect(Membership::query()->count())->toBe(0);
});

it('does not let a bulk change reach another workspace or run without one', function () {
    expect(ApiToken::query()->update(['name' => 'changed']))->toBe(0)
        ->and(Membership::query()->delete())->toBe(0);

    $this->context->run($this->first->workspace->id, fn () => ApiToken::query()->update(['name' => 'changed']));

    expect($this->context->run($this->second->workspace->id, fn () => ApiToken::query()->value('name')))->toBe('test token');
});

it('restores the earlier workspace after a nested run, also when it throws', function () {
    $this->context->set($this->first->workspace->id);

    expect($this->context->run($this->second->workspace->id, fn () => Membership::query()->count()))->toBe(1)
        ->and($this->context->id())->toBe($this->first->workspace->id);

    try {
        $this->context->run($this->second->workspace->id, fn () => throw new RuntimeException('stop'));
    } catch (RuntimeException) {
        // expected
    }

    expect($this->context->id())->toBe($this->first->workspace->id);
});

it('refuses to create a scoped row without a workspace or for another one', function () {
    $create = fn (array $extra = []) => (new Membership)->forceFill(['user_id' => $this->second->user->id, 'role' => Role::Viewer] + $extra)->save();

    expect($create)->toThrow(WorkspaceContextException::class);

    $this->context->set($this->first->workspace->id);
    expect(fn () => $create(['workspace_id' => $this->second->workspace->id]))->toThrow(WorkspaceContextException::class);

    $create();
    expect(Membership::query()->where('user_id', $this->second->user->id)->value('workspace_id'))->toBe($this->first->workspace->id);
});

it('reads nothing in a queue job that carries no workspace, and its own rows in one that does', function () {
    // A workspace set by the dispatching code must not reach the job, and is still set afterwards.
    $this->context->set($this->first->workspace->id);
    CountRowsJob::dispatch(null);
    expect(CountRowsJob::$seen)->toBe(['memberships' => 0, 'tokens' => 0])
        ->and($this->context->id())->toBe($this->first->workspace->id);

    expect(fn () => FailingJob::dispatch())->toThrow(RuntimeException::class);
    expect($this->context->id())->toBe($this->first->workspace->id);
    $this->context->clear();

    CountRowsJob::dispatch($this->first->workspace->id);
    expect(CountRowsJob::$seen)->toBe(['memberships' => 2, 'tokens' => 2])
        ->and($this->context->id())->toBeNull();
});

it('reads nothing in a console command that sets no workspace', function () {
    Artisan::command('probe:rows {workspace?}', function (WorkspaceContext $context) {
        $workspace = $this->argument('workspace');
        $count = fn (): int => Membership::query()->count();
        $this->line('rows='.($workspace === null ? $count() : $context->run((int) $workspace, $count)));
    });

    $this->artisan('probe:rows')->expectsOutput('rows=0')->assertSuccessful();
    $this->artisan('probe:rows', ['workspace' => $this->first->workspace->id])->expectsOutput('rows=2')->assertSuccessful();
});

it('gives each request a clean context and leaves none behind', function () {
    call($this->first->token, 'GET', "api/v1/workspaces/{$this->first->workspace->id}/members")->assertOk()->assertJsonCount(2, 'data');
    expect(app(WorkspaceContext::class)->id())->toBeNull()
        ->and(auth()->user())->toBeNull();

    // A workspace left set by earlier code is not inherited by a request without a token.
    app(WorkspaceContext::class)->set($this->first->workspace->id);
    call(null, 'GET', "api/v1/workspaces/{$this->first->workspace->id}/members")->assertUnauthorized();
    expect(app(WorkspaceContext::class)->id())->toBeNull();

    call($this->second->token, 'GET', "api/v1/workspaces/{$this->second->workspace->id}/members")->assertOk()->assertJsonCount(1, 'data');
});

it('keeps workspaces themselves outside the scope, behind memberships', function () {
    // The model has no scope of its own; in the database it is the policy that shows the current workspace only.
    expect(Workspace::query()->count())->toBe(2)
        ->and(Membership::acrossWorkspacesFor($this->first->user->id)->pluck('workspace_id')->all())->toBe([$this->first->workspace->id]);
});
