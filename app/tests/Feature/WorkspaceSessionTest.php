<?php

use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * The setting on the database session, per unit of work, on the one connection every unit of
 * work in this process reuses: a request, a queue job, a console command. After each of them
 * the session names no workspace, whatever happened inside.
 */

function settingOnSession(): ?string
{
    return DB::scalar("select current_setting('app.workspace_id', true)");
}

// Bare SQL, so only the database's policy decides what comes back.
function membersSeenBySql(): int
{
    return (int) DB::scalar('select count(*) from memberships');
}

beforeEach(function () {
    $this->context = app(WorkspaceContext::class);
    $this->a = actor();
    $this->b = actor();
    $this->idA = $this->a->workspace->id;
    $this->idB = $this->b->workspace->id;
});

it('shows a workspace row only inside that workspace', function () {
    // The model has no scope of its own: it is the database that shows the current workspace and no other.
    expect(Workspace::query()->count())->toBe(0)
        ->and($this->context->run($this->idA, fn () => Workspace::query()->pluck('id')->all()))->toBe([$this->idA]);
});

it('lets a test see the rows of a workspace that was made without the model noticing', function () {
    // With bare SQL and an id of its own choosing, far past the sequence: no model event fires, and no id is taken.
    $id = 900_000_000 + $this->idB;
    $this->context->run($id, function () use ($id): void {
        DB::insert('insert into workspaces (id, name) values (?, ?)', [$id, 'Quiet']);
        DB::insert('insert into memberships (workspace_id, user_id, role) values (?, ?, ?)', [$id, $this->a->user->id, 'viewer']);
    });

    expect(everywhere('workspaces')->where('name', 'Quiet')->count())->toBe(1)
        ->and(everywhere('memberships')->count())->toBe(3)
        ->and(everywhere('memberships')->where('role', 'viewer')->value('workspace_id'))->toBe($id);
});

it('follows the context: set, run, nested run and clear', function () {
    expect(settingOnSession())->toBe('')->and(membersSeenBySql())->toBe(0);

    $this->context->set($this->idA);
    expect(settingOnSession())->toBe((string) $this->idA)->and(membersSeenBySql())->toBe(1);

    $inside = $this->context->run($this->idB, fn (): array => [settingOnSession(), DB::scalar('select workspace_id from memberships')]);
    expect($inside)->toBe([(string) $this->idB, $this->idB])
        ->and(settingOnSession())->toBe((string) $this->idA);

    $this->context->clear();
    expect(settingOnSession())->toBe('')->and(membersSeenBySql())->toBe(0);
});

it('leaves no workspace on the connection after a request, also one that failed', function () {
    $seen = [];
    DB::listen(function (QueryExecuted $query) use (&$seen): void {
        if (str_contains($query->sql, 'from "memberships"')) {
            $seen[] = $query->connectionName;
        }
    });

    call($this->a->token, 'GET', "api/v1/workspaces/{$this->idA}/members")->assertOk()->assertJsonCount(1, 'data');
    expect(settingOnSession())->toBe('')->and(membersSeenBySql())->toBe(0);

    // The next request on the same connection is another workspace's, then one that is refused.
    call($this->b->token, 'GET', "api/v1/workspaces/{$this->idB}/members")->assertOk()->assertJsonCount(1, 'data');
    expect(settingOnSession())->toBe('');

    call($this->a->token, 'GET', "api/v1/workspaces/{$this->idB}/members")->assertNotFound();
    expect(settingOnSession())->toBe('');

    call($this->a->token, 'PATCH', "api/v1/workspaces/{$this->idA}/members/999999", ['role' => 'viewer'])->assertNotFound();
    expect(settingOnSession())->toBe('')->and(membersSeenBySql())->toBe(0)
        // One connection served them all.
        ->and(array_unique($seen))->toBe(['pgsql']);
});

it('sets the workspace only once the token is known, so an unauthenticated request reads nothing', function () {
    $this->context->set($this->idA);

    call(null, 'GET', "api/v1/workspaces/{$this->idA}/members")->assertUnauthorized();

    expect(settingOnSession())->toBe('')->and(membersSeenBySql())->toBe(0);
});

it('takes the workspace of a console command from its option and clears it after', function () {
    $this->artisan('workspace:probe', ['--workspace' => $this->idA])
        ->expectsOutput("command: workspace={$this->idA} members=1")
        ->assertSuccessful();
    expect(settingOnSession())->toBe('')->and($this->context->id())->toBeNull();

    $this->artisan('workspace:probe')->expectsOutput('Give the workspace with --workspace=<id>.')->assertExitCode(2);
    $this->artisan('workspace:probe', ['--workspace' => '1 or 1=1'])->assertExitCode(2);
    $this->artisan('workspace:probe', ['--workspace' => 999999])->expectsOutput('There is no workspace 999999.')->assertExitCode(1);

    expect(settingOnSession())->toBe('')->and(membersSeenBySql())->toBe(0);
});

it('writes the setting again after a rollback undid it', function () {
    // Set inside a transaction that is rolled back: the database forgets it, the context does not.
    try {
        DB::transaction(function (): void {
            $this->context->set($this->idA);

            throw new RuntimeException('undo');
        });
    } catch (RuntimeException) {
    }

    expect($this->context->id())->toBe($this->idA)
        ->and(settingOnSession())->toBe((string) $this->idA);

    // Left inside a transaction that is rolled back: the database would bring it back.
    try {
        DB::transaction(function (): void {
            $this->context->clear();

            throw new RuntimeException('undo');
        });
    } catch (RuntimeException) {
    }

    expect($this->context->id())->toBeNull()
        ->and(settingOnSession())->toBe('')
        ->and(membersSeenBySql())->toBe(0);
});

it('lets the first failure through when a statement fails inside a workspace, and ends with no workspace', function () {
    $failed = null;

    try {
        DB::transaction(fn () => $this->context->run($this->idA, fn () => DB::statement('select 1 / 0')));
    } catch (QueryException $e) {
        $failed = $e->getCode();
    }

    // Division by zero, not "the transaction is aborted" from the context leaving the workspace.
    expect($failed)->toBe('22012')
        ->and($this->context->id())->toBeNull()
        ->and(settingOnSession())->toBe('')
        ->and(membersSeenBySql())->toBe(0);
});
