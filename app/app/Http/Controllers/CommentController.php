<?php

namespace App\Http\Controllers;

use App\Comments\CommentFilter;
use App\Comments\ListQuery;
use App\Enums\RowStatus;
use App\Http\Present;
use App\Models\Comment;
use App\Models\ImportRow;
use App\Search\CommentCorpus;
use App\Themes\Mentions;
use Citable\Retrieval\Exceptions\InvalidConfiguration;
use Citable\Retrieval\Exceptions\InvalidQuery;
use Citable\Retrieval\Exceptions\SearchFailed;
use Citable\Retrieval\Outcome;
use Citable\Retrieval\Record\RecordSchema;
use Citable\Retrieval\Retriever;
use Citable\Retrieval\Scope;
use Citable\Retrieval\SearchRequest;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use JsonException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class CommentController extends Controller
{
    /**
     * The comments of a filter. Without search words: every comment of the filter in the order
     * of its id, paged, with the total from the same filter. With them: the best matches of the
     * retrieval package's keyword search inside the filter, best first, paged through that one
     * search's hits, and the total of those hits still in the filter.
     */
    public function index(Request $request, string $workspace): JsonResponse
    {
        $workspaceRow = $this->currentWorkspace();
        Gate::authorize('view', $workspaceRow);
        // The one reading of the query string: the web page forwards its own address here unread.
        $query = ListQuery::fromRequest($request);
        try {
            // Search words are checked against the package's settings, so a bad setting can show here first.
            $filter = CommentFilter::fromQuery($query);
        } catch (InvalidConfiguration $e) {
            self::notSetUp($e);
        }

        if ($filter->words === null) {
            $read = fn (): JsonResponse => $this->page(
                $request,
                $filter->comments(),
                'id',
                fn (Comment $comment): array => Present::comment($comment, null),
                counted: $filter->comments(),
                presentAll: fn (Collection $rows): array => $this->presentAll($rows, $filter->theme),
                given: $query->values(),
                more: fn (?string $next): array => ['query' => self::applied($filter, 'id', $next)],
            );

            return is_int($filter->theme) ? $this->snapshot($read) : $read();
        }

        return $this->search($query, $filter, $workspaceRow->id);
    }

    /**
     * The query as it was applied, so a client can show and link to exactly this list.
     *
     * @return array<string, mixed>
     */
    private static function applied(CommentFilter $filter, string $sort, ?string $next): array
    {
        return $filter->applied() + ['sort' => $sort, 'cursor' => $next];
    }

    public function show(string $workspace, string $comment): JsonResponse
    {
        Gate::authorize('view', $this->currentWorkspace());
        $found = Comment::query()->find((int) $comment);

        if ($found === null) {
            throw new NotFoundHttpException;
        }

        return response()->json(['data' => $this->presentAll(new Collection([$found]))[0]]);
    }

    private function search(ListQuery $query, CommentFilter $filter, int $workspaceId): JsonResponse
    {
        [$size, $given] = $this->pageSizeAndCursor($query->values());

        if ($given === null) {
            $search = $this->runSearch($filter, $workspaceId);
            $rank = 0;
        } else {
            [$searchId, $rank] = $this->searchCursor($given, $filter, $workspaceId);
            $search = $this->recordedSearch($searchId, $workspaceId);
        }

        // The page is a slice of that one search's ordered hits. Each row is read again, so one
        // that has gone or left the filter since is not shown, and no other moves into its place.
        $keys = $search['keys'];
        $slice = array_slice($keys, $rank, $size);
        [$rows, $total] = $this->rowsWithTotal(
            $filter->comments()->whereIn('id', $slice),
            $filter->comments()->whereIn('id', $keys),
        );
        $byId = $rows->keyBy('id');
        $page = new Collection(array_values(array_filter(array_map(fn (int $key): ?Comment => $byId->get($key), $slice))));
        $next = $search['id'] !== null && $rank + $size < count($keys)
            ? $this->encodeSearchCursor($search['id'], $rank + $size, $filter, $workspaceId)
            : null;

        return response()->json([
            'data' => $this->presentAll($page),
            'meta' => [
                'total' => $total,
                'per_page' => $size,
                'next_cursor' => $next,
                'query' => self::applied($filter, 'best_match', $next),
                'search' => [
                    'id' => $search['id'],
                    'outcome' => $search['outcome'],
                    'ranking_version' => $search['ranking_version'],
                    // The package returns at most this many matches; more may exist.
                    'limit' => $search['limit'],
                    'limited' => count($keys) >= $search['limit'],
                ],
            ],
        ]);
    }

    /**
     * Runs the search inside the whole filter. Label filters reach the package as the ids of the
     * comments that carry the labels, within its limit on such a list; beyond it the search is
     * refused, never cut short. Both run in one repeatable-read transaction on the application's
     * connection, the package's too, which it joins under a savepoint of its own.
     *
     * @return array{id: string|null, keys: list<int>, outcome: string, ranking_version: string, limit: int}
     */
    private function runSearch(CommentFilter $filter, int $workspaceId): array
    {
        // The comments' own connection, which the package uses too: its connection setting is pinned to the default.
        $connection = (new Comment)->getConnection();
        $outermost = $connection->transactionLevel() === 0;

        // The labelled ids and the search read one snapshot, so the ids are all the search could rank.
        return $connection->transaction(function () use ($connection, $outermost, $filter, $workspaceId): array {
            if ($outermost) {
                $connection->statement('set transaction isolation level repeatable read');
            }

            return $this->searchInSnapshot($filter, $workspaceId);
        });
    }

    /**
     * @return array{id: string|null, keys: list<int>, outcome: string, ranking_version: string, limit: int}
     */
    private function searchInSnapshot(CommentFilter $filter, int $workspaceId): array
    {
        $labelled = null;
        if ($filter->labels !== []) {
            $labelled = array_map(intval(...), $filter->comments()->orderBy('id')->limit(Scope::MAX_IN_VALUES + 1)->pluck('id')->all());
            if (count($labelled) > Scope::MAX_IN_VALUES) {
                throw ValidationException::withMessages(['label' => [
                    'A search with label filters looks through at most '.Scope::MAX_IN_VALUES.' comments that carry the labels; narrow the filter or search without the label filters.',
                ]]);
            }
            if ($labelled === []) {
                // Nothing to look through, so no search runs and none is recorded.
                return ['id' => null, 'keys' => [], 'outcome' => Outcome::NoMatch->value, 'ranking_version' => CommentCorpus::ranking()->name, 'limit' => Retriever::MAX_LIMIT];
            }
        }

        try {
            // Resolved here, so a bad search setting stops searches only, not the list.
            $result = app(Retriever::class)->search(new CommentCorpus, new SearchRequest(
                (string) $filter->words,
                $filter->scope($workspaceId, $labelled),
                limit: Retriever::MAX_LIMIT,
                ranking: CommentCorpus::ranking()->name,
            ));
        } catch (InvalidQuery) {
            throw ValidationException::withMessages(['q' => ['The search words must be text without control characters.']]);
        } catch (InvalidConfiguration $e) {
            self::notSetUp($e);
        } catch (SearchFailed $e) {
            self::unavailable($e->timedOut() ? 'The search took too long. Narrow the filter and try again.' : 'The search could not be run. Try again.');
        }

        return [
            'id' => $result->recordId,
            'keys' => array_map(intval(...), $result->keys()),
            'outcome' => $result->outcome->value,
            'ranking_version' => $result->rankingVersion,
            'limit' => $result->limit,
        ];
    }

    /**
     * A search of this workspace as its record keeps it: the hits in their order.
     *
     * @return array{id: string, keys: list<int>, outcome: string, ranking_version: string, limit: int}
     */
    private function recordedSearch(string $id, int $workspaceId): array
    {
        $record = DB::table(RecordSchema::TABLE)
            ->where('id', $id)
            ->where('corpus', CommentCorpus::NAME)
            ->where('scope_column', CommentCorpus::SCOPE_COLUMN)
            ->where('scope_value', (string) $workspaceId)
            ->first(['results', 'ranking_version', 'result_limit']);
        $results = is_object($record) && is_string($record->results ?? null) ? json_decode($record->results, true) : null;

        if (! is_object($record) || ! is_array($results)) {
            self::refuseCursor();
        }

        $keys = [];
        foreach ($results as $hit) {
            if (is_array($hit) && is_numeric($hit['key'] ?? null)) {
                $keys[] = (int) $hit['key'];
            }
        }

        return [
            'id' => $id,
            'keys' => $keys,
            // Only a search with hits gives out a cursor.
            'outcome' => Outcome::Hits->value,
            'ranking_version' => (string) $record->ranking_version,
            'limit' => (int) $record->result_limit,
        ];
    }

    // Sealed with the application's key, so a client can neither read nor change what it is bound to.
    private function encodeSearchCursor(string $searchId, int $rank, CommentFilter $filter, int $workspaceId): string
    {
        return Crypt::encryptString(json_encode([
            'search' => $searchId,
            'rank' => $rank,
            'workspace' => $workspaceId,
            'filter' => $filter->fingerprint(),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * The search and the place in its hits that a cursor names, if it was given out for this
     * workspace and this very filter.
     *
     * @return array{string, int}
     */
    private function searchCursor(string $given, CommentFilter $filter, int $workspaceId): array
    {
        try {
            $fields = json_decode(Crypt::decryptString($given), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            self::refuseCursor();
        }

        if (! is_array($fields) || ! is_string($fields['search'] ?? null) || ! is_int($fields['rank'] ?? null) || $fields['rank'] < 1
            || ($fields['workspace'] ?? null) !== $workspaceId || ($fields['filter'] ?? null) !== $filter->fingerprint()) {
            self::refuseCursor();
        }

        return [$fields['search'], $fields['rank']];
    }

    private static function refuseCursor(): never
    {
        throw ValidationException::withMessages(['cursor' => ['The cursor is not one this list gave out.']]);
    }

    /**
     * Comments with their spans and the import that added each, read together for a page.
     *
     * @param  Collection<int, Comment>  $comments
     * @return list<array<string, mixed>>
     */
    private function presentAll(Collection $comments, int|string|null $theme = null): array
    {
        $comments->load('spans');
        $keys = $comments->pluck('dedup_key')->filter()->unique()->values()->all();
        $imports = $keys === [] ? [] : ImportRow::query()
            ->whereIn('dedup_key', $keys)
            ->where('status', RowStatus::Stored)
            // Newest first, so the first import that stored a row is the one each key keeps.
            ->orderByDesc('id')
            ->get(['dedup_key', 'import_id'])
            ->mapWithKeys(fn (ImportRow $row): array => [(string) $row->dedup_key => $row->import_id])
            ->all();

        $ranges = [];
        if (is_int($theme) && $comments->isNotEmpty()) {
            $parts = Mentions::segments($theme)->whereIn('comment_id', $comments->modelKeys())
                ->orderBy('start_offset')->orderBy('end_offset')->get(['comment_id', 'start_offset', 'end_offset']);
            foreach ($parts as $part) {
                $ranges[$part->comment_id][] = ['start' => $part->start_offset, 'end' => $part->end_offset];
            }
        }

        return array_values($comments->map(fn (Comment $comment): array => Present::comment($comment, $imports[$comment->dedup_key] ?? null)
            + (is_int($theme) ? ['theme_ranges' => $ranges[$comment->id] ?? []] : []))->all());
    }

    private static function notSetUp(InvalidConfiguration $e): never
    {
        // Its message names a setting, never a value, so the log tells a maintainer which one.
        report($e);
        self::unavailable('Search is not set up correctly.');
    }

    // A 503 that says why; the general handler would say only "Server Error". The text names no value.
    private static function unavailable(string $message): never
    {
        throw new HttpResponseException(response()->json(['message' => $message], 503, ['Retry-After' => '5']));
    }
}
