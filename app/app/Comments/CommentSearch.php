<?php

namespace App\Comments;

use App\Models\Comment;
use App\Search\CommentCorpus;
use App\Support\Rows;
use Citable\Retrieval\Outcome;
use Citable\Retrieval\Ranking\RankingRegistry;
use Citable\Retrieval\Record\RecordSchema;
use Citable\Retrieval\Record\SearchRecorder;
use Citable\Retrieval\Retriever;
use Citable\Retrieval\Scope;
use Citable\Retrieval\SearchRequest;
use Citable\Retrieval\Settings;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CommentSearch
{
    public static function record(string $id, int $workspaceId): ?object
    {
        return DB::table(RecordSchema::TABLE)
            ->where('id', $id)
            ->where('corpus', CommentCorpus::NAME)
            ->where('scope_column', CommentCorpus::SCOPE_COLUMN)
            ->where('scope_value', (string) $workspaceId)
            ->first(['results', 'ranking_version', 'result_limit']);
    }

    /** @return array{id: string|null, keys: list<int>, outcome: string, ranking_version: string, limit: int} */
    public static function run(CommentFilter $filter, int $workspaceId, ?int $timeout = null): array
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
                return self::nothingToSearch();
            }
        } elseif ($filter->language !== null && ! Comment::query()->where('language', $filter->language)->exists()) {
            // The record keeps the scope, so a typed language reaches it only when a comment already holds it.
            return self::nothingToSearch();
        }

        // Resolved here, so a bad search setting stops searches only, not the list.
        $retriever = app(Retriever::class);
        // Retrieval sets its own statement timeout inside the caller's transaction.
        if ($timeout !== null && app(Settings::class)->timeoutMilliseconds > $timeout) {
            $retriever = new Retriever(
                app(ConnectionResolverInterface::class),
                app(RankingRegistry::class),
                app(SearchRecorder::class),
                Settings::fromArray(['timeout_ms' => $timeout] + Config::array('retrieval')),
            );
        }
        $result = $retriever->search(new CommentCorpus, new SearchRequest(
            (string) $filter->words,
            $filter->scope($workspaceId, $labelled),
            limit: Retriever::MAX_LIMIT,
            ranking: CommentCorpus::ranking()->name,
        ));

        return [
            'id' => $result->recordId,
            'keys' => array_map(intval(...), $result->keys()),
            'outcome' => $result->outcome->value,
            'ranking_version' => $result->rankingVersion,
            'limit' => $result->limit,
        ];
    }

    /** @return array{id: null, keys: list<int>, outcome: string, ranking_version: string, limit: int} */
    private static function nothingToSearch(): array
    {
        // No search runs and none is recorded.
        return ['id' => null, 'keys' => [], 'outcome' => Outcome::NoMatch->value, 'ranking_version' => CommentCorpus::ranking()->name, 'limit' => Retriever::MAX_LIMIT];
    }

    /**
     * @param  list<int>  $keys
     * @return array{Collection<int, Comment>, int}
     */
    public static function page(CommentFilter $filter, array $keys, int $rank, int $size): array
    {
        $slice = array_slice($keys, $rank, $size);
        [$rows, $total] = Rows::withTotal(
            $filter->comments()->whereIn('id', $slice),
            $filter->comments()->whereIn('id', $keys),
        );
        $byId = $rows->keyBy('id');
        $page = new Collection(array_values(array_filter(array_map(fn (int $key): ?Comment => $byId->get($key), $slice))));

        return [$page, $total];
    }
}
