<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Http\Middleware\AuthenticateApiToken;
use App\Models\ApiToken;
use App\Models\Membership;
use App\Models\User;
use App\Models\Workspace;
use App\Support\RequestBody;
use App\Support\WorkspaceContext;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

abstract class Controller
{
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

        $bearer = ApiToken::lockBearer($this->token($request)->id);

        if ($bearer === null || ! $bearer->isUsable()) {
            throw new AuthenticationException;
        }
    }

    /**
     * The row of the current workspace, before any other lock. The writes of one workspace take
     * turns on it, so a membership or invitation another request is still creating cannot be
     * missed: every read a decision rests on comes after this, never before.
     */
    protected function lockWorkspace(): void
    {
        $id = $this->context()->id();

        if ($id === null || Workspace::query()->lockForUpdate()->find($id) === null) {
            throw new NotFoundHttpException;
        }
    }

    /**
     * Every owner row of the current workspace and the rows of the given people, in one query
     * by id, after the workspace row.
     *
     * @param  list<int>  $userIds
     */
    protected function lockMemberships(array $userIds): void
    {
        Membership::query()
            ->where(fn (Builder $query) => $query->where('role', Role::Owner)->orWhereIn('user_id', $userIds))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /**
     * One page of a list, in the order of one stable key, with a bounded size.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  Closure(TModel): array<string, mixed>  $present
     */
    protected function page(Request $request, Builder $query, string $key, Closure $present): JsonResponse
    {
        [$size, $after] = $this->pageRequest($request, $key);

        // A plain keyset query: nothing but the validated cursor decides where the page starts.
        $rows = $query
            ->when($after !== null, fn (Builder $query) => $query->where($query->qualifyColumn($key), '>', $after))
            ->orderBy($key)
            ->limit($size + 1)
            ->get();

        $items = $rows->take($size);
        $last = $items->last();
        $next = $rows->count() > $size && $last !== null
            ? (new Cursor([$key => $last->getAttribute($key), '_pointsToNextItems' => true]))->encode()
            : null;

        return response()->json([
            'data' => $items->map($present)->values()->all(),
            'meta' => ['per_page' => $size, 'next_cursor' => $next],
        ]);
    }

    /**
     * The page size and the key to start after, from the query string only. A cursor must decode
     * to exactly the key this list is ordered by; anything else is a client error, not a failure later.
     *
     * @return array{int, int|null}
     */
    private function pageRequest(Request $request, string $key): array
    {
        $max = Config::integer('lists.max_page_size');

        $given = Validator::make($request->query(), [
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:'.$max],
            'cursor' => ['sometimes', 'string', 'max:1024'],
        ])->validate();

        $size = (int) ($given['per_page'] ?? min(Config::integer('lists.default_page_size'), $max));

        if (! isset($given['cursor'])) {
            return [$size, null];
        }

        $cursor = Cursor::fromEncoded($given['cursor']);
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
}
