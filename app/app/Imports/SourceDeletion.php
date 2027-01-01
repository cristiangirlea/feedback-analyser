<?php

namespace App\Imports;

use App\Investigations\Investigations;
use App\Models\AgentRun;
use App\Models\AgentRunSource;
use App\Models\Comment;
use App\Models\Import;
use App\Models\Question;
use App\Models\Segment;
use App\Models\Source;
use App\Models\Theme;
use App\Models\ThemeAssignment;
use App\Models\ThemeExemplar;
use App\Models\ThemeRule;
use App\Models\ThemeSuggestion;
use App\Models\Workspace;
use App\Support\Audit;
use App\Support\NestedLoops;
use App\Themes\ThemeCentres;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * The one way a source is deleted. Every table that points at a source is named here, and a
 * test reads the catalogue for such tables: one added later fails it until it is listed.
 * What hangs from these rows (import rows, segments, vectors) goes with them by the foreign
 * keys, which the same test checks. The uploads of its imports are deleted from the disk.
 */
final readonly class SourceDeletion
{
    /** @var array<string, class-string<Model>> table => model, in the order they are emptied */
    public const array REMOVES = [
        'agent_run_sources' => AgentRunSource::class,
        'comments' => Comment::class,
        'imports' => Import::class,
    ];

    public function __construct(private Uploads $uploads) {}

    // Call inside the transaction that holds the workspace's row and the source's.
    public function delete(Source $source, ?int $userId): void
    {
        $workspaceId = $source->workspace_id;
        // After the workspace and the source, the imports: the order the worker locks them in too.
        $stored = Import::query()->where('source_id', $source->id)->orderBy('id')->lockForUpdate()->pluck('stored_name')->filter()->all();

        $segments = Segment::query()->whereIn('comment_id', Comment::query()->where('source_id', $source->id)->select('id'));
        $affected = NestedLoops::without(fn () => ThemeAssignment::query()->whereIn('segment_id', $segments->select('id'))->distinct()->pluck('theme_id')->all());

        $themes = Theme::query()->where(fn ($query) => $query->whereIn('id', $affected)
            ->orWhereJsonContains('departed_source_ids', [$source->id]));
        app(Investigations::class)->forgetSource($source->id, (clone $themes)->select('id'), $userId);

        $this->forgetQuotes($source->id);

        $modelId = Workspace::query()->whereKey($workspaceId)->value('embedding_model_id');
        if ($affected !== [] && is_int($modelId)) {
            ThemeCentres::removing($modelId, $source->id);
        }

        foreach (self::REMOVES as $model) {
            $model::query()->where('source_id', $source->id)->delete();
        }

        $source->delete();
        ThemeSuggestion::query()->where(fn ($query) => $query->whereIn('theme_id', $affected)->orWhereIn('other_theme_id', $affected))->delete();
        // An edit can leave words behind after the last member of a source moves away.
        foreach ($themes->lazyById() as $theme) {
            $theme->departed_source_ids = array_values(array_diff($theme->departed_source_ids, [$source->id]));
            $this->retainWords($theme, in_array($theme->id, $affected, true));
        }

        // The audit row has no foreign key to the source, so it outlives it.
        Audit::record(Audit::SOURCE_DELETED, Audit::SUBJECT_SOURCE, $source->id, $userId);

        DB::afterCommit(function () use ($workspaceId, $stored): void {
            foreach ($stored as $name) {
                $this->uploads->delete($workspaceId, (string) $name);
            }
        });
    }

    private function forgetQuotes(int $source): void
    {
        $comments = Comment::query()->where('source_id', $source);
        // A typed citation lets the workspace and comment id index serve each lookup under row security.
        $citedSource = Comment::query()->select('source_id')->whereColumn('comments.id', 'citation.comment_id');
        $questions = Question::query()->whereExists(fn ($query) => $query
            ->selectRaw('1')
            ->fromRaw('jsonb_to_recordset(questions.citations) citation(comment_id bigint)')
            ->where($citedSource, '=', $source));

        foreach ($questions->lockForUpdate()->lazyById() as $question) {
            $citations = $question->citations;
            $removed = (clone $comments)->whereKey(array_column($citations, 'comment_id'))->pluck('id');
            foreach ($citations as $index => $citation) {
                if ($removed->containsStrict($citation['comment_id'])) {
                    $citations[$index]['quote'] = null;
                }
            }
            $question->citations = $citations;
            if (! $question->save()) {
                throw new \LogicException('The quotes could not be removed.');
            }
        }
    }

    private function retainWords(Theme $theme, bool $affected): void
    {
        $members = Segment::query()->whereIn('id', ThemeAssignment::query()->where('theme_id', $theme->id)->select('segment_id'));
        if ($affected && ! $members->exists() && $theme->named_by === 'model' && ! ThemeRule::query()->where('theme_id', $theme->id)->exists()
            && ! Theme::query()->where('merged_into_id', $theme->id)->exists()
            && ! AgentRun::query()->where('theme_id', $theme->id)->exists()) {
            $theme->delete();

            return;
        }

        $wanted = array_flip(array_column($theme->keywords, 'term'));
        $kept = $wanted === [] ? [] : NestedLoops::without(function () use ($members, $wanted): array {
            $kept = [];
            foreach ($members->cursor() as $member) {
                $text = preg_replace('/\[[A-Z][A-Z0-9_]*\]/', ' ', $member->masked_text);
                preg_match_all('/\p{L}{2,}/u', mb_convert_case((string) $text, MB_CASE_FOLD, 'UTF-8'), $words);
                foreach ($words[0] as $word) {
                    if (isset($wanted[$word])) {
                        $kept[$word] = true;
                    }
                }
                if (count($kept) === count($wanted)) {
                    break;
                }
            }

            return $kept;
        });
        $theme->keywords = array_values(array_filter($theme->keywords, fn ($keyword) => isset($kept[$keyword['term']])));
        if ($theme->named_by === 'model' && ($affected || $theme->model_named || $wanted !== [] || $theme->description !== null)) {
            $theme->name = Theme::nameFrom($theme->keywords);
        }
        $theme->description = null;
        $theme->model_named = false;
        ThemeExemplar::query()->where('theme_id', $theme->id)->delete();
        $theme->save();
    }
}
