<?php

namespace App\Comments;

use App\Enums\ImportStatus;
use App\Enums\RowStatus;
use App\Investigations\Investigations;
use App\Models\AgentRun;
use App\Models\Comment;
use App\Models\Import;
use App\Models\ImportRow;
use App\Models\Question;
use App\Models\Segment;
use App\Models\Source;
use App\Models\Theme;
use App\Models\ThemeAssignment;
use App\Models\ThemeExemplar;
use App\Models\ThemeRule;
use App\Models\ThemeSuggestion;
use App\Models\Workspace;
use App\Support\NestedLoops;
use App\Support\WorkspaceContext;
use App\Themes\KeywordMatches;
use App\Themes\ThemeCentres;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final readonly class CommentDeletion
{
    /** @param Builder<Comment> $comments
     * @param  list<int>  $sources
     * @param  list<int>|null  $ids
     */
    private function __construct(
        private Builder $comments,
        private array $sources,
        private ?array $ids,
    ) {}

    public static function source(Source $source, ?int $userId): void
    {
        (new self(Comment::query()->where('source_id', $source->id), [$source->id], null))->remove($userId);
    }

    /** @param non-empty-list<int> $ids */
    public static function batch(array $ids): void
    {
        $comments = Comment::query()->whereKey($ids);
        $sources = Source::query()->whereIn('id', (clone $comments)->select('source_id'))->orderBy('id')->lockForUpdate()->pluck('id')->all();
        $rows = ImportRow::query()->whereIn('status', [RowStatus::Stored, RowStatus::Duplicate])
            ->whereIn('dedup_key', (clone $comments)->select('dedup_key'));
        $imports = Import::query()->whereIn('id', (clone $rows)->select('import_id'))->orderBy('id')->lockForUpdate()->pluck('id');

        // A live upload still needs its fingerprint. It gives it up when it finishes.
        Import::withoutTimestamps(fn () => Import::query()->whereKey($imports->all())->whereIn('status', [ImportStatus::Running, ImportStatus::Parsed])
            ->update(['comments_expired' => true]));
        Import::query()->whereKey($imports->all())->where('status', ImportStatus::Finished)
            ->update(['file_hash' => DB::raw("concat('expired:', id)")]);
        // A parser resuming a file still counts earlier duplicates to number repeated rows.
        $rows->where('status', RowStatus::Stored)->update(['dedup_key' => null]);

        (new self($comments, $sources, $ids))->remove(null);
    }

    private function remove(?int $userId): void
    {
        $segments = Segment::query()->whereIn('comment_id', $this->ids ?? (clone $this->comments)->select('id'));
        $removed = $this->ids === null ? [] : array_flip((clone $segments)->pluck('id')->all());
        $affected = NestedLoops::without(fn () => ThemeAssignment::query()->whereIn('segment_id', $segments->select('id'))->distinct()->pluck('theme_id')->all());
        $themes = Theme::query()->where(fn ($query) => $query->whereIn('id', $affected)
            ->orWhereRaw('exists (select 1 from jsonb_array_elements_text(departed_source_ids) s where s::bigint = any(?::bigint[]))', ['{'.implode(',', $this->sources).'}']));
        app(Investigations::class)->forgetComments($this->comments, $this->sources, $this->ids, (clone $themes)->select('id'), $userId);
        $this->forgetQuotes();

        $modelId = Workspace::query()->whereKey(app(WorkspaceContext::class)->id())->value('embedding_model_id');
        if ($affected !== [] && is_int($modelId)) {
            ThemeCentres::removing($modelId, $this->ids ?? $this->sources[0]);
        }

        $deleted = $this->comments->delete();
        if ($this->ids !== null && $deleted !== count($this->ids)) {
            throw new \LogicException('The deletion count changed under lock.');
        }
        ThemeSuggestion::query()->where(fn ($query) => $query->whereIn('theme_id', $affected)->orWhereIn('other_theme_id', $affected))->delete();
        foreach ($themes->lazyById() as $theme) {
            $lostInput = array_intersect_key(array_flip($theme->naming_segment_ids ?? []), $removed) !== [];
            $this->retainWords($theme, in_array($theme->id, $affected, true), $lostInput);
        }
    }

    private function forgetQuotes(): void
    {
        $questions = Question::query();
        if ($this->ids !== null) {
            $questions->whereRaw('exists (select 1 from jsonb_to_recordset(citations) citation(comment_id bigint) where comment_id = any(?::bigint[]))',
                ['{'.implode(',', $this->ids).'}']);
        } else {
            // A typed citation lets the workspace and comment id index serve each lookup under row security.
            $citedSource = Comment::query()->select('source_id')->whereColumn('comments.id', 'citation.comment_id');
            $questions->whereExists(fn ($query) => $query->selectRaw('1')
                ->fromRaw('jsonb_to_recordset(questions.citations) citation(comment_id bigint)')
                ->where($citedSource, '=', $this->sources[0]));
        }

        foreach ($questions->lockForUpdate()->lazyById() as $question) {
            $citations = $question->citations;
            $removed = (clone $this->comments)->whereKey(array_column($citations, 'comment_id'))->pluck('id');
            foreach ($citations as $index => $citation) {
                if ($removed->containsStrict($citation['comment_id'])) {
                    $citations[$index]['quote'] = null;
                    if ($this->ids !== null) {
                        $citations[$index]['comment_deleted'] = true;
                    }
                }
            }
            $question->citations = $citations;
            if (! $question->save()) {
                throw new \LogicException('The quotes could not be removed.');
            }
        }
    }

    private function retainWords(Theme $theme, bool $affected, bool $lostInput): void
    {
        if ($affected && ! ThemeAssignment::query()->where('theme_id', $theme->id)->exists() && $theme->named_by === 'model' && ! ThemeRule::query()->where('theme_id', $theme->id)->exists()
            && ! Theme::query()->where('merged_into_id', $theme->id)->exists()
            && ! AgentRun::query()->where('theme_id', $theme->id)->exists()) {
            if (! $theme->delete()) {
                throw new \LogicException('The empty theme could not be removed.');
            }

            return;
        }

        $terms = array_column($theme->keywords, 'term');
        $kept = KeywordMatches::for($theme, $terms);
        $theme->keyword_segment_ids = array_values(array_unique($kept));
        $unknown = $theme->naming_segment_ids === null && ($theme->hasModelName() || $theme->description !== null);
        if ($this->ids === null || $lostInput || $unknown || count($kept) !== count($terms)) {
            $theme->departed_source_ids = array_values(array_diff($theme->departed_source_ids, $this->sources));
            $theme->keywords = array_values(array_filter($theme->keywords, fn ($keyword) => isset($kept[$keyword['term']])));
            if ($theme->named_by === 'model') {
                $theme->name = Theme::nameFrom($theme->keywords);
            }
            $theme->description = null;
            $theme->model_named = false;
            $theme->naming_segment_ids = null;
            ThemeExemplar::query()->where('theme_id', $theme->id)->delete();
        }
        if ($theme->isDirty() && ! $theme->save()) {
            throw new \LogicException('The theme words could not be updated.');
        }
    }
}
