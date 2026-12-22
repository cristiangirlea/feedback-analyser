<?php

use App\Enums\Role;
use App\Exceptions\WorkspaceContextException;
use App\Models\ApiToken;
use App\Models\Concerns\BelongsToWorkspace;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\Segment;
use App\Support\WorkspaceContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

// A scoped model that can be restored; no table of this slice can, and the guard must cover it.
final class GuardProbe extends Model
{
    use BelongsToWorkspace, SoftDeletes;

    protected $table = 'guard_probes';

    protected $guarded = [];
}

// The first layer alone: the database shows and takes every row here, so only the model's guard is in the way.
beforeEach(function () {
    withoutDatabasePolicies();

    $this->a = actor();
    $this->b = actor();
    $this->context = app(WorkspaceContext::class);
    $this->inA = fn (Closure $do) => $this->context->run($this->a->workspace->id, $do);
    $this->inB = fn (Closure $do) => $this->context->run($this->b->workspace->id, $do);
    $this->tokenOfA = fn (): ApiToken => ($this->inA)(fn () => ApiToken::query()->findOrFail($this->a->tokenId));
    $this->nameOfA = fn () => everywhere('api_tokens')->where('id', $this->a->tokenId)->value('name');
});

it('refuses to save a loaded row with no workspace set or from another workspace', function () {
    $token = ($this->tokenOfA)();
    $token->name = 'changed';

    expect(fn () => $token->save())->toThrow(WorkspaceContextException::class, 'No workspace is set');
    expect(fn () => ($this->inB)(fn () => $token->save()))->toThrow(WorkspaceContextException::class, 'other than the current one');
    expect(($this->nameOfA)())->toBe('test token');

    ($this->inA)(fn () => $token->save());
    expect(($this->nameOfA)())->toBe('changed');
});

it('refuses to update or touch a loaded row with no workspace set or from another workspace', function () {
    $token = ($this->tokenOfA)();

    expect(fn () => $token->update(['name' => 'changed']))->toThrow(WorkspaceContextException::class);
    expect(fn () => ($this->inB)(fn () => $token->update(['name' => 'changed'])))->toThrow(WorkspaceContextException::class);
    expect(fn () => ($this->inB)(fn () => $token->increment('id')))->toThrow(WorkspaceContextException::class);
    expect(($this->nameOfA)())->toBe('test token');
});

it('refuses to delete a loaded row with no workspace set or from another workspace', function () {
    $token = ($this->tokenOfA)();

    expect(fn () => $token->delete())->toThrow(WorkspaceContextException::class);
    expect(fn () => ($this->inB)(fn () => $token->delete()))->toThrow(WorkspaceContextException::class);
    expect(everywhere('api_tokens')->where('id', $this->a->tokenId)->exists())->toBeTrue();

    ($this->inA)(fn () => $token->delete());
    expect(everywhere('api_tokens')->where('id', $this->a->tokenId)->exists())->toBeFalse();
});

it('still confines a save and a delete to the workspace when model events are muted', function () {
    $token = ($this->tokenOfA)();
    $token->name = 'changed quietly';

    // With events off the guard cannot throw, so the query itself must match no row.
    $token->saveQuietly();
    ($this->inB)(fn () => $token->saveQuietly());
    ($this->inB)(fn () => $token->deleteQuietly());
    Model::withoutEvents(fn () => $token->delete());

    expect(($this->nameOfA)())->toBe('test token');
});

it('refuses to create a row with events muted when no workspace is set or for another one', function () {
    $new = fn (array $extra = []) => (new Invitation)->forceFill($extra + [
        'email' => 'quiet@example.test', 'role' => Role::Viewer, 'prefix' => 'aaaaaaaaaaaa',
        'secret_hash' => str_repeat('a', 64), 'expires_at' => now()->addDay(),
    ]);

    expect(fn () => $new()->saveQuietly())->toThrow(WorkspaceContextException::class);
    expect(fn () => ($this->inB)(fn () => $new(['workspace_id' => $this->a->workspace->id])->saveQuietly()))->toThrow(WorkspaceContextException::class);
    expect(everywhere('invitations')->count())->toBe(0);

    ($this->inB)(fn () => $new()->saveQuietly());
    expect(everywhere('invitations')->value('workspace_id'))->toBe($this->b->workspace->id);
});

it('never lets the workspace of a row change', function () {
    $token = ($this->tokenOfA)();
    $token->workspace_id = $this->b->workspace->id;

    expect(fn () => ($this->inA)(fn () => $token->save()))->toThrow(WorkspaceContextException::class, 'cannot change');
    expect(fn () => ($this->inB)(fn () => $token->save()))->toThrow(WorkspaceContextException::class);
    expect(fn () => ($this->inA)(fn () => $token->saveQuietly()))->toThrow(WorkspaceContextException::class, 'cannot change');

    // In bulk too, also under a qualified column name.
    expect(fn () => ($this->inA)(fn () => ApiToken::query()->update(['workspace_id' => $this->b->workspace->id])))
        ->toThrow(WorkspaceContextException::class, 'cannot change');
    expect(fn () => ($this->inA)(fn () => ApiToken::query()->update(['api_tokens.workspace_id' => $this->b->workspace->id])))
        ->toThrow(WorkspaceContextException::class, 'cannot change');

    expect(everywhere('api_tokens')->where('id', $this->a->tokenId)->value('workspace_id'))->toBe($this->a->workspace->id);
});

it('applies the scope to bulk update and bulk delete', function () {
    expect(ApiToken::query()->update(['name' => 'changed']))->toBe(0)
        ->and(ApiToken::query()->delete())->toBe(0);

    expect(($this->inB)(fn () => ApiToken::query()->update(['name' => 'changed'])))->toBe(1)
        ->and(($this->nameOfA)())->toBe('test token');

    expect(($this->inB)(fn () => Membership::query()->where('id', '>', 0)->delete()))->toBe(1)
        ->and(everywhere('memberships')->where('workspace_id', $this->a->workspace->id)->count())->toBe(1);
});

it('refuses every bulk insert through the model, with or without a workspace', function (Closure $insert) {
    $row = ['workspace_id' => $this->a->workspace->id, 'user_id' => $this->b->user->id, 'role' => 'viewer'];

    expect(fn () => $insert($row))->toThrow(WorkspaceContextException::class, 'in bulk');
    expect(fn () => ($this->inA)(fn () => $insert($row)))->toThrow(WorkspaceContextException::class, 'in bulk');
    expect(everywhere('memberships')->where('user_id', $this->b->user->id)->count())->toBe(1);
})->with([
    'insert' => [fn (array $row) => Membership::query()->insert($row)],
    'insert of several' => [fn (array $row) => Membership::insert([$row, $row])],
    'insertGetId' => [fn (array $row) => Membership::query()->insertGetId($row)],
    'insertOrIgnore' => [fn (array $row) => Membership::query()->insertOrIgnore($row)],
    'insertUsing' => [fn (array $row) => Membership::query()->insertUsing(array_keys($row), DB::table('memberships')->select(array_keys($row)))],
    'upsert' => [fn (array $row) => Membership::query()->upsert([$row], ['workspace_id', 'user_id'], ['role'])],
    'updateOrInsert' => [fn (array $row) => Membership::query()->updateOrInsert(['user_id' => $row['user_id']], $row)],
]);

describe('the bulk insert of segments', function () {
    beforeEach(function () {
        $this->comment = commentIn($this->a->workspace, sourceIn($this->a->workspace), 'Ab.');
        // Segments keep their row security here, so each workspace's are counted inside it.
        $this->segments = fn (): int => ($this->inA)(fn () => DB::table('segments')->count()) + ($this->inB)(fn () => DB::table('segments')->count());
        $this->segment = fn (int $ordinal, array $extra = []): Segment => (new Segment(['comment_id' => $this->comment->id, 'ordinal' => $ordinal, 'start_offset' => 0, 'end_offset' => 1, 'masked_text' => 'A']))->forceFill($extra);
    });

    it('inserts new segments only as their own saves would, for the current workspace', function () {
        $new = $this->segment;

        expect(fn () => Segment::insertNew([$new(0)]))->toThrow(WorkspaceContextException::class, 'No workspace');
        expect(fn () => ($this->inA)(fn () => Segment::insertNew([$new(0), $new(1, ['workspace_id' => $this->b->workspace->id])])))
            ->toThrow(WorkspaceContextException::class, 'other than the current');
        ($this->inA)(fn () => $new(9)->save());
        expect(fn () => ($this->inA)(fn () => Segment::insertNew([Segment::query()->firstOrFail()])))->toThrow(WorkspaceContextException::class, 'in bulk');
        expect(fn () => ($this->inA)(fn () => Segment::insertNew([$new(0), new ApiToken(['name' => 'x'])])))->toThrow(WorkspaceContextException::class, 'in bulk');
        expect(fn () => ($this->inA)(fn () => Segment::insertNew([$new(0), $new(1, ['id' => 999999])])))->toThrow(WorkspaceContextException::class, 'in bulk');

        // A listener that moves a row to another workspace after the stamp: the insert of a single save refuses that too.
        Segment::creating(function (Segment $segment): void {
            if ($segment->ordinal === 1) {
                $segment->workspace_id = $this->b->workspace->id;
            }
        });
        expect(fn () => ($this->inA)(fn () => Segment::insertNew([$new(0), $new(1)])))->toThrow(WorkspaceContextException::class, 'in bulk');
        expect(($this->segments)())->toBe(1);

        expect(($this->inA)(fn () => Segment::insertNew([$new(2), $new(3)])))->toBe(2);
        expect(($this->inA)(fn () => DB::table('segments')->orderBy('ordinal')->pluck('ordinal')->all()))->toBe([2, 3, 9]);
    });

    it('fires saving, stamps the workspace and fires creating in the order a save does', function () {
        $seen = [];
        foreach (['saving', 'creating'] as $event) {
            Segment::registerModelEvent($event, function (Segment $segment) use (&$seen, $event): void {
                $seen[] = [$segment->ordinal, $event, $segment->workspace_id];
            });
        }

        ($this->inA)(fn () => ($this->segment)(0)->save());
        ($this->inA)(fn () => Segment::insertNew([($this->segment)(1)]));

        $a = $this->a->workspace->id;
        expect($seen)->toBe([[0, 'saving', null], [0, 'creating', $a], [1, 'saving', null], [1, 'creating', $a]]);
    });

    it('writes none of the segments when a listener halts any one of them', function (string $event) {
        Segment::registerModelEvent($event, fn (Segment $segment): ?bool => $segment->ordinal === 1 ? false : null);

        expect(fn () => ($this->inA)(fn () => Segment::insertNew([($this->segment)(0), ($this->segment)(1), ($this->segment)(2)])))
            ->toThrow(LogicException::class, 'none of them was written');
        expect(($this->segments)())->toBe(0);
    })->with(['saving', 'creating']);

    it('writes through the table and connection of the segments themselves, and one of each to a call', function () {
        // Made by the role that owns the tables, granted by hand and dropped after the test's transaction.
        $schema = Schema::connection(TestCase::OWNER_CONNECTION);
        $schema->dropIfExists('segment_probes');
        $this->beforeApplicationDestroyed(fn () => $schema->dropIfExists('segment_probes'));
        $schema->create('segment_probes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id');
            $table->unsignedBigInteger('comment_id');
            $table->unsignedInteger('ordinal');
            $table->unsignedInteger('start_offset');
            $table->unsignedInteger('end_offset');
            $table->text('masked_text');
        });
        $role = '"'.config('database.connections.pgsql.username').'"';
        asOwner()->statement("grant select, insert on segment_probes to {$role}");
        asOwner()->statement("grant usage on sequence segment_probes_id_seq to {$role}");
        $inProbe = fn (int $ordinal): Segment => ($this->segment)($ordinal)->setTable('segment_probes');

        expect(($this->inA)(fn () => Segment::insertNew([$inProbe(0), $inProbe(1)])))->toBe(2)
            ->and(DB::table('segment_probes')->count())->toBe(2)
            ->and(($this->segments)())->toBe(0);
        expect(fn () => ($this->inA)(fn () => Segment::insertNew([$inProbe(2), ($this->segment)(3)])))->toThrow(WorkspaceContextException::class, 'in bulk');

        // A connection to a database that does not exist: the insert fails there, and nowhere else.
        config(['database.connections.segment_probe' => ['database' => 'fa_no_such_database'] + config('database.connections.pgsql')]);
        $elsewhere = fn (int $ordinal): Segment => ($this->segment)($ordinal)->setConnection('segment_probe');
        expect(fn () => ($this->inA)(fn () => Segment::insertNew([$elsewhere(4), ($this->segment)(5)])))->toThrow(WorkspaceContextException::class, 'in bulk');

        try {
            ($this->inA)(fn () => Segment::insertNew([$elsewhere(4), $elsewhere(5)]));
            $failedOn = null;
        } catch (QueryException $e) {
            $failedOn = $e->connectionName;
        }

        expect($failedOn)->toBe('segment_probe')
            ->and(($this->segments)())->toBe(0)
            ->and(DB::table('segment_probes')->count())->toBe(2);
    });
});

it('confines a forced delete through the builder to the current workspace', function () {
    $delete = fn () => ApiToken::query()->where('id', $this->a->tokenId)->forceDelete();
    $unscoped = fn () => ApiToken::query()->withoutGlobalScopes()->where('id', $this->a->tokenId)->forceDelete();

    // The framework runs this on the bare query; neither no workspace nor another one may reach the row.
    expect($delete())->toBe(0)
        ->and(($this->inB)($delete))->toBe(0)
        ->and($unscoped())->toBe(0)
        ->and(($this->inB)($unscoped))->toBe(0)
        ->and(($this->inB)(fn () => ApiToken::query()->withoutGlobalScopes()->delete()))->toBe(1)
        ->and(everywhere('api_tokens')->where('id', $this->a->tokenId)->exists())->toBeTrue();

    expect(($this->inA)($delete))->toBe(1);
});

it('never moves a row to another workspace by counting, through the builder or a model, events muted or not', function (Closure $move) {
    $other = $this->b->workspace->id - $this->a->workspace->id;
    $token = ($this->tokenOfA)();

    expect(fn () => ($this->inA)(fn () => $move($token, $other)))->toThrow(WorkspaceContextException::class, 'cannot change');
    expect(everywhere('api_tokens')->where('id', $this->a->tokenId)->value('workspace_id'))->toBe($this->a->workspace->id);
})->with([
    'increment' => [fn (ApiToken $token, int $by) => ApiToken::query()->increment('workspace_id', $by)],
    'decrement' => [fn (ApiToken $token, int $by) => ApiToken::query()->decrement('workspace_id', -$by)],
    'increment, qualified' => [fn (ApiToken $token, int $by) => ApiToken::query()->increment('api_tokens.workspace_id', $by)],
    'increment with it among the extra columns' => [fn (ApiToken $token, int $by) => ApiToken::query()->increment('id', 0, ['workspace_id' => $token->workspace_id + $by])],
    'incrementEach' => [fn (ApiToken $token, int $by) => ApiToken::query()->incrementEach(['workspace_id' => $by])],
    'decrementEach' => [fn (ApiToken $token, int $by) => ApiToken::query()->decrementEach(['workspace_id' => -$by])],
    'incrementEach with it among the extra columns' => [fn (ApiToken $token, int $by) => ApiToken::query()->incrementEach(['id' => 0], ['workspace_id' => $token->workspace_id + $by])],
    'a model increment' => [fn (ApiToken $token, int $by) => $token->increment('workspace_id', $by)],
    'a model increment with events muted' => [fn (ApiToken $token, int $by) => $token->incrementQuietly('workspace_id', $by)],
    'a model decrement with events muted' => [fn (ApiToken $token, int $by) => $token->decrementQuietly('workspace_id', -$by)],
]);

it('confines counting through the builder to the current workspace', function () {
    $id = fn (int $tokenId) => everywhere('api_tokens')->where('id', $tokenId)->value('user_id');
    $userOfA = $id($this->a->tokenId);

    // Counting an ordinary column is allowed, and reaches only the rows of the workspace that is set.
    expect(ApiToken::query()->withoutGlobalScopes()->increment('user_id', 0))->toBe(0)
        ->and(($this->inB)(fn () => ApiToken::query()->withoutGlobalScopes()->incrementEach(['user_id' => 0])))->toBe(1)
        ->and(($this->inB)(fn () => ApiToken::query()->withoutGlobalScopes()->decrement('user_id', 0)))->toBe(1)
        ->and($id($this->a->tokenId))->toBe($userOfA);
});

it('has no switch that lets a builder insert, and refuses the remaining ways round the model', function () {
    expect(method_exists(ApiToken::query(), 'allowModelInsert'))->toBeFalse();

    // Even a single row for the current workspace is refused unless it is the model's own save.
    $row = ['workspace_id' => $this->a->workspace->id, 'user_id' => $this->b->user->id, 'role' => 'viewer'];
    expect(fn () => ($this->inA)(fn () => Membership::query()->insertGetId($row)))->toThrow(WorkspaceContextException::class, 'in bulk');
    expect(fn () => ($this->inA)(fn () => (new Membership)->newModelQuery()->insert($row)))->toThrow(WorkspaceContextException::class, 'in bulk');

    // A model whose own attributes name another workspace cannot insert itself there either.
    $foreign = (new Membership)->forceFill($row);
    expect(fn () => ($this->inB)(fn () => $foreign->newModelQuery()->insert($foreign->getAttributes())))->toThrow(WorkspaceContextException::class, 'in bulk');

    expect(fn () => ($this->inA)(fn () => Membership::query()->truncate()))->toThrow(WorkspaceContextException::class);
    expect(fn () => ($this->inA)(fn () => Membership::query()->updateFrom(['role' => 'owner'])))->toThrow(WorkspaceContextException::class);
    expect(everywhere('memberships')->count())->toBe(2);
});

it('guards restoring like every other write', function () {
    // Made by the role that owns the tables and left without a policy: here the guard of the model stands alone.
    $schema = Schema::connection(TestCase::OWNER_CONNECTION);
    $schema->dropIfExists('guard_probes');
    // Dropped once this test's transaction has ended; until then it holds the table.
    $this->beforeApplicationDestroyed(fn () => $schema->dropIfExists('guard_probes'));
    $schema->create('guard_probes', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('workspace_id');
        $table->string('note');
        $table->softDeletes();
        $table->timestamps();
    });
    // No table reaches the application by default, so this one is granted by hand.
    $role = '"'.config('database.connections.pgsql.username').'"';
    asOwner()->statement("grant select, insert, update, delete on guard_probes to {$role}");
    asOwner()->statement("grant usage on sequence guard_probes_id_seq to {$role}");

    $probe = ($this->inA)(fn () => GuardProbe::query()->create(['note' => 'kept']));
    ($this->inA)(fn () => $probe->delete());
    $deletedAt = fn () => DB::table('guard_probes')->where('id', $probe->id)->value('deleted_at');
    expect($deletedAt())->not->toBeNull();

    expect(fn () => $probe->restore())->toThrow(WorkspaceContextException::class);
    expect(fn () => ($this->inB)(fn () => $probe->restore()))->toThrow(WorkspaceContextException::class);
    expect(fn () => ($this->inB)(fn () => $probe->forceDelete()))->toThrow(WorkspaceContextException::class);
    expect($deletedAt())->not->toBeNull();

    // Another workspace cannot even find the deleted row to restore it.
    expect(($this->inB)(fn () => GuardProbe::query()->withTrashed()->count()))->toBe(0);

    ($this->inA)(fn () => $probe->restore());
    expect($deletedAt())->toBeNull();
});

it('does not reload a row for another workspace', function () {
    $token = ($this->tokenOfA)();

    expect(($this->inB)(fn () => $token->fresh()))->toBeNull()
        ->and($token->fresh())->toBeNull()
        ->and(($this->inA)(fn () => $token->fresh()?->id))->toBe($this->a->tokenId);
});

it('keeps a write inside the workspace when the caller\'s own conditions hold an "or"', function (Closure $write) {
    $rowOfA = fn () => everywhere('api_tokens')->where('id', $this->a->tokenId)->first(['name', 'user_id']);
    $before = $rowOfA();

    // "id is A's token, or id is nobody's" must still mean: among the rows of the workspace that is set.
    // The branch that matches another workspace's row comes first: left ungrouped, the workspace
    // condition would bind to the last branch only and this one would get through.
    $query = fn () => ApiToken::query()->withoutGlobalScopes()->where('id', $this->a->tokenId)->orWhere('id', -1);

    expect(($this->inB)(fn () => $write($query())))->toBe(0)
        ->and($write($query()))->toBe(0)
        ->and($rowOfA())->toEqual($before);

    // With an "or" that matches every row, only the current workspace's row is reached.
    $all = fn () => ApiToken::query()->withoutGlobalScopes()->where('id', '>', 0)->orWhere('id', -1);
    expect(($this->inB)(fn () => $write($all())))->toBe(1)
        ->and($rowOfA())->toEqual($before);
})->with([
    'forceDelete' => [fn ($query) => $query->forceDelete()],
    'delete' => [fn ($query) => $query->delete()],
    'update' => [fn ($query) => $query->update(['name' => 'changed'])],
    'increment' => [fn ($query) => $query->increment('user_id', 0, ['name' => 'changed'])],
    'incrementEach' => [fn ($query) => $query->incrementEach(['user_id' => 0], ['name' => 'changed'])],
]);
