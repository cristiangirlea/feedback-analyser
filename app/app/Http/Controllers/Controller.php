<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Http\Middleware\AuthenticateApiToken;
use App\Models\ApiToken;
use App\Models\Comment;
use App\Models\Membership;
use App\Models\User;
use App\Models\Workspace;
use App\Support\RequestBody;
use App\Support\WorkspaceContext;
use App\Support\WorkspaceLocks;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

abstract class Controller
{
    /** @param Closure(): JsonResponse $read */
    protected function snapshot(Closure $read): JsonResponse
    {
        $connection = (new Comment)->getConnection();
        $outermost = $connection->transactionLevel() === 0;

        return $connection->transaction(function () use ($read, $connection, $outermost): JsonResponse {
            if ($outermost) {
                $connection->statement('set transaction isolation level repeatable read, read only');
            }

            return $read();
        });
    }

    protected function user(Request $request): User
    {
        $user = $request->user();

        if (! $user instanceof User) {
            throw new AuthenticationException;
        }

        return $user;
    }

    protected function token(Request $request): ApiToken
    {
        $token = $request->attributes->get(AuthenticateApiToken::TOKEN_ATTRIBUTE);

        if (! $token instanceof ApiToken) {
            throw new AuthenticationException;
        }

        return $token;
    }

    // Read at use: a controller can outlive the request whose context it was built with.
    protected function context(): WorkspaceContext
    {
        return app(WorkspaceContext::class);
    }

    // The workspace of the token, which is the only one a request can act in.
    protected function currentWorkspace(): Workspace
    {
        $id = $this->context()->id();
        $workspace = $id === null ? null : Workspace::query()->find($id);

        if ($workspace === null) {
            throw new NotFoundHttpException;
        }

        return $workspace;
    }

    /**
     * Validates the body alone; a field given in the query string does not count.
     *
     * @param  array<string, mixed>  $rules
     * @param  array<array-key, mixed>|null  $body
     * @return array<string, mixed>
     */
    protected function validateBody(Request $request, array $rules, ?array $body = null): array
    {
        return Validator::make($body ?? RequestBody::of($request), $rules)->validate();
    }

    /**
     * Call first inside the transaction of every protected write. The lock order is the same
     * everywhere, so two writes can never wait on each other: the workspace row; every membership
     * row the write needs, in one query by id; the bearer token; any other token or invitation row.
     *
     * The role checked next cannot change before the commit, and a bearer token revoked or
     * expired since the request was authenticated stops the write here.
     *
     * @param  list<int>|Closure(): list<int>  $userIds  the people the write is about, besides the caller;
     *                                                   a closure is called once the workspace is locked
     */
    protected function lockForWrite(Request $request, array|Closure $userIds = []): void
    {
        $this->lockWorkspace();
        $userIds = $userIds instanceof Closure ? $userIds() : $userIds;
        $this->lockMemberships([$this->user($request)->id, ...$userIds]);

        $bearer = ApiToken::lockBearer($this->token($request));

        if ($bearer === null || ! $bearer->isUsable()) {
            throw new AuthenticationException;
        }
    }

    // Both locks are taken by one class, the same for a controller and for the token service.
    protected function lockWorkspace(): void
    {
        app(WorkspaceLocks::class)->workspace();
    }

    /**
     * @param  list<int>  $userIds
     */
    protected function lockMemberships(array $userIds): void
    {
        app(WorkspaceLocks::class)->memberships($userIds);
    }

    /**
     * One page of a list, in the order of one stable key, with a bounded size.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  Closure(TModel): array<string, mixed>  $present
     * @param  Builder<TModel>|null  $counted  the same filter once more, when the answer is to say how many rows it has in all
     * @param  (Closure(Collection<int, TModel>): list<array<string, mixed>>)|null  $presentAll  instead of $present, for a page whose rows are read together
     * @param  array<string, mixed>|null  $given  the page size and cursor as a list read them itself, instead of the request's query
     * @param  (Closure(string|null): array<string, mixed>)|null  $more  more of the answer's meta, given the next cursor
     */
    protected function page(Request $request, Builder $query, string $key, Closure $present, ?Builder $counted = null, ?Closure $presentAll = null, ?array $given = null, ?Closure $more = null): JsonResponse
    {
        [$size, $after] = $this->pageRequest($given ?? $request->query(), $key);

        // A plain keyset query: nothing but the validated cursor decides where the page starts.
        $query
            ->when($after !== null, fn (Builder $query) => $query->where($query->qualifyColumn($key), '>', $after))
            ->orderBy($key)
            ->limit($size + 1);

        $total = null;
        if ($counted !== null) {
            [$rows, $total] = $this->rowsWithTotal($query, $counted, $key);
        } else {
            $rows = $query->get();
        }

        $items = $rows->take($size);
        $last = $items->last();
        $next = $rows->count() > $size && $last !== null
            ? (new Cursor([$key => $last->getAttribute($key), '_pointsToNextItems' => true]))->encode()
            : null;
        $meta = $total === null ? [] : ['total' => $total];

        return response()->json([
            'data' => $presentAll !== null ? $presentAll(new Collection($items->values()->all())) : $items->map($present)->values()->all(),
            'meta' => $meta + ['per_page' => $size, 'next_cursor' => $next] + ($more !== null ? $more($next) : []),
        ]);
    }

    /**
     * The rows of a query and the number of rows of a second one, read by one statement, so both
     * are of one moment also when the first has no row: the count is the statement's one row,
     * and the rows are joined to it.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $rows
     * @param  Builder<TModel>  $counted
     * @param  string|null  $orderBy  the column the rows keep their order by
     * @return array{Collection<int, TModel>, int}
     */
    protected function rowsWithTotal(Builder $rows, Builder $counted, ?string $orderBy = null): array
    {
        $model = $rows->getModel();
        // Both stay model queries, so each carries the workspace scope into the statement.
        $total = (clone $counted)->reorder()->selectRaw('count(*) as list_total');
        $statement = $model->getConnection()->query()
            ->fromSub($total, 'counted')
            ->leftJoinSub($rows, 'page_rows', fn (JoinClause $join) => $join->on(new Expression('true'), '=', new Expression('true')))
            ->select(['counted.list_total', 'page_rows.*'])
            ->when($orderBy !== null, fn (QueryBuilder $query) => $query->orderBy('page_rows.'.$orderBy));

        $found = $statement->get();
        $first = $found->first();
        $count = is_object($first) && is_numeric($first->list_total ?? null) ? (int) $first->list_total : 0;
        $attributes = [];
        foreach ($found as $row) {
            $values = (array) $row;
            unset($values['list_total']);
            // The one row of an empty page carries the count alone.
            if (($values[$model->getKeyName()] ?? null) !== null) {
                $attributes[] = $values;
            }
        }

        // The relations the rows query asked for are loaded as its own get() would.
        $models = $rows->eagerLoadRelations($model->newQuery()->hydrate($attributes)->all());

        return [$model->newCollection($models), $count];
    }

    /**
     * The page size and the key to start after, from the query string only. A cursor must decode
     * to exactly the key this list is ordered by; anything else is a client error, not a failure later.
     *
     * @param  array<string, mixed>  $query
     * @return array{int, int|null}
     */
    protected function pageRequest(array $query, string $key): array
    {
        [$size, $given] = $this->pageSizeAndCursor($query);

        if ($given === null) {
            return [$size, null];
        }

        $cursor = Cursor::fromEncoded($given);
        $fields = $cursor?->toArray() ?? [];
        ksort($fields);

        $wellFormed = array_keys($fields) === ['_pointsToNextItems', $key]
            && $fields['_pointsToNextItems'] === true
            && is_int($fields[$key]);

        if ($cursor === null || ! $wellFormed) {
            throw ValidationException::withMessages(['cursor' => ['The cursor is not one this list gave out.']]);
        }

        return [$size, $fields[$key]];
    }

    /**
     * The page size and the cursor as given, from the query string only.
     *
     * @param  array<string, mixed>  $query
     * @return array{int, string|null}
     */
    protected function pageSizeAndCursor(array $query): array
    {
        $max = Config::integer('lists.max_page_size');

        $given = Validator::make($query, [
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:'.$max],
            'cursor' => ['sometimes', 'string', 'max:1024'],
        ])->validate();

        return [(int) ($given['per_page'] ?? min(Config::integer('lists.default_page_size'), $max)), $given['cursor'] ?? null];
    }
}
