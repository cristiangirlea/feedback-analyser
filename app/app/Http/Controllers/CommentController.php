<?php

namespace App\Http\Controllers;

use App\Comments\CommentFilter;
use App\Enums\RowStatus;
use App\Http\Present;
use App\Models\Comment;
use App\Models\ImportRow;
use App\Search\CommentCorpus;
use Citable\Retrieval\Exceptions\InvalidConfiguration;
use Citable\Retrieval\Exceptions\InvalidQuery;
use Citable\Retrieval\Exceptions\SearchFailed;
use Citable\Retrieval\Retriever;
use Citable\Retrieval\SearchRequest;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class CommentController extends Controller
{
    /**
     * The comments of a filter. Without search words: every comment of the filter in the order
     * of its id, paged, with the total from the same filter. With them: the best matches of the
     * retrieval package's keyword search inside the filter, best first, and the total of the
     * same matches.
     */
    public function index(Request $request, string $workspace): JsonResponse
    {
        $workspaceRow = $this->currentWorkspace();
        Gate::authorize('view', $workspaceRow);
        $filter = CommentFilter::fromRequest($request);

        if ($filter->query === null) {
            return $this->page(
                $request,
                $filter->comments(),
                'id',
                fn (Comment $comment): array => Present::comment($comment, null),
                counted: $filter->comments(),
                presentAll: $this->presentAll(...),
            );
        }

        return $this->search($request, $filter, $workspaceRow->id);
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

    private function search(Request $request, CommentFilter $filter, int $workspaceId): JsonResponse
    {
        [$size, $offset] = $this->pageRequest($request, 'rank');
        $offset ??= 0;
        if ($offset < 0) {
            throw ValidationException::withMessages(['cursor' => ['The cursor is not one this list gave out.']]);
        }

        try {
            // Resolved here, so a bad search setting stops searches only, not the list.
            $result = app(Retriever::class)->search(new CommentCorpus, new SearchRequest(
                (string) $filter->query,
                $filter->scope($workspaceId),
                limit: Retriever::MAX_LIMIT,
                ranking: CommentCorpus::ranking()->name,
            ));
        } catch (InvalidQuery) {
            throw ValidationException::withMessages(['q' => ['The search words must be text without control characters.']]);
        } catch (InvalidConfiguration $e) {
            // Its message names a setting, never a value, so the log tells a maintainer which one.
            report($e);
            self::unavailable('Search is not set up correctly.');
        } catch (SearchFailed $e) {
            self::unavailable($e->timedOut() ? 'The search took too long. Narrow the filter and try again.' : 'The search could not be run. Try again.');
        }

        $keys = $result->keys();
        // One statement gives the list and its total: the matches that also pass the rest of the filter.
        $matches = $keys === [] ? new Collection : $filter->comments()->whereIn('id', $keys)->get()->keyBy('id');
        $ranked = new Collection(array_values(array_filter(
            array_map(fn (int|string $key): ?Comment => $matches->get($key), $keys),
        )));

        $page = new Collection($ranked->slice($offset, $size)->values()->all());
        $next = $offset + $size < $ranked->count()
            ? (new Cursor(['rank' => $offset + $size, '_pointsToNextItems' => true]))->encode()
            : null;

        return response()->json([
            'data' => $this->presentAll($page),
            'meta' => [
                'total' => $ranked->count(),
                'per_page' => $size,
                'next_cursor' => $next,
                'search' => [
                    'id' => $result->recordId,
                    'outcome' => $result->outcome->value,
                    'ranking_version' => $result->rankingVersion,
                    // The package returns at most this many matches; more may exist.
                    'limit' => $result->limit,
                    'limited' => count($keys) >= $result->limit,
                ],
            ],
        ]);
    }

    /**
     * Comments with their spans and the import that added each, read in two queries for a page.
     *
     * @param  Collection<int, Comment>  $comments
     * @return list<array<string, mixed>>
     */
    private function presentAll(Collection $comments): array
    {
        $comments->load('spans');
        $keys = $comments->pluck('dedup_key')->filter()->unique()->values()->all();
        $imports = $keys === [] ? [] : ImportRow::query()
            ->whereIn('dedup_key', $keys)
            ->where('status', RowStatus::Stored)
            ->orderBy('id')
            ->get(['dedup_key', 'import_id'])
            ->mapWithKeys(fn (ImportRow $row): array => [(string) $row->dedup_key => $row->import_id])
            ->all();

        return array_values($comments->map(fn (Comment $comment): array => Present::comment($comment, $imports[$comment->dedup_key] ?? null))->all());
    }

    // A 503 that says why; the general handler would say only "Server Error". The text names no value.
    private static function unavailable(string $message): never
    {
        throw new HttpResponseException(response()->json(['message' => $message], 503, ['Retry-After' => '5']));
    }
}
