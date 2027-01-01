<?php

namespace App\Tools;

use App\Comments\CommentFilter;
use App\Comments\CommentSearch;
use App\Models\Comment;
use App\Models\Theme;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\Config;
use Illuminate\Validation\ValidationException;

final class SearchComments
{
    /**
     * @param  array<array-key, mixed>  $arguments
     * @return array<string, mixed>
     */
    public static function read(array $arguments): array
    {
        Arguments::check($arguments, [
            'words' => 'sometimes|required|string',
            'theme_id' => 'sometimes|'.Arguments::ID,
            'theme_sentiment' => 'sometimes|required|string',
            'from' => 'sometimes|'.Arguments::DATE,
            'to' => 'sometimes|'.Arguments::DATE,
            'rating' => 'sometimes|required|integer:strict',
            'language' => 'sometimes|required|string',
            'limit' => 'sometimes|required|integer:strict|between:1,20',
        ]);
        if (! isset($arguments['words']) && ! isset($arguments['theme_id'])) {
            Arguments::refuse('words');
        }

        $size = $arguments['limit'] ?? 10;
        unset($arguments['limit']);
        $values = [];
        foreach ($arguments as $key => $value) {
            $values[match ($key) {
                'words' => 'q',
                'theme_id' => 'theme',
                default => (string) $key,
            }] = (string) $value;
        }
        try {
            $filter = CommentFilter::fromValues($values, searchTheme: true);
        } catch (ValidationException $e) {
            if (isset($e->errors()['q'])) {
                Arguments::refuse('words');
            }

            throw $e;
        }
        if ($filter->words !== null) {
            $search = CommentSearch::run($filter, (int) app(WorkspaceContext::class)->id(), Config::integer('agent.statement_timeout_ms'));
            $keys = $search['keys'];
            if ($filter->theme !== null) {
                // Keep the search order, filtering the whole candidate list in the same snapshot before paging.
                $matches = $filter->comments()->whereKey($keys)->pluck('id')->all();
                $keys = array_values(array_intersect($keys, $matches));
            }
            [$page, $total] = CommentSearch::page($filter, $keys, 0, $size);
            $limited = count($search['keys']) >= $search['limit'];
        } else {
            Theme::query()->findOrFail($arguments['theme_id'], ['id']);
            $total = $filter->comments()->count();
            $page = $filter->comments()->orderByRaw('commented_at desc nulls last')->orderByDesc('id')->limit($size)->get();
            $limited = false;
        }

        return [
            'comments' => $page->map(fn (Comment $comment) => GetComment::present($comment, preview: true))->all(),
            'total' => $total,
            'limited' => $limited,
        ];
    }
}
