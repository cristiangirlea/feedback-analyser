<?php

namespace App\Tools;

use App\Enums\AgentRunStatus;
use App\Models\AgentRun;
use App\Models\AgentRunSource;
use App\Models\Comment;
use App\Models\Segment;
use App\Models\Source;
use App\Models\Theme;
use App\Models\ThemeAssignment;
use App\Models\Workspace;
use App\Support\NestedLoops;
use App\Support\WorkspaceContext;
use App\Themes\KeywordMatches;
use Illuminate\Support\Facades\DB;

final class ToolReads
{
    /** @var list<int> */
    private array $comments = [];

    /** @var list<int> */
    private array $sources = [];

    /** @var array<int, int> */
    private array $versions = [];

    /** @var list<int> */
    private array $unknown = [];

    /** @param array<array-key, mixed> $data */
    public function capture(Tool $tool, array $data): void
    {
        $this->comments = match ($tool) {
            Tool::GetComment => [$data['id']],
            Tool::SearchComments => array_column($data['comments'], 'id'),
            default => [],
        };
        $themes = match ($tool) {
            Tool::ThemeStats => [$data],
            Tool::RelatedThemes => $data,
            Tool::GetComment => $data['themes'],
            default => [],
        };
        if ($themes === []) {
            return;
        }

        // Resolve the words in the tool's snapshot, before taking any lock.
        $current = Theme::query()->whereKey(array_column($themes, 'id'))->get()->keyBy('id');
        $inputs = [];
        foreach ($themes as $row) {
            $theme = $current->get($row['id']) ?? abort(404);
            $this->versions[$theme->id] = $theme->version;
            $terms = array_column($row['keywords'] ?? [], 'term');
            if ($theme->hasModelName() || isset($row['description'])) {
                // The model saw every keyword and can repeat one in another form.
                $terms = array_column($theme->keywords, 'term');
                if ($theme->naming_segment_ids === null) {
                    $this->unknown[] = $theme->id;
                } else {
                    array_push($inputs, ...$theme->naming_segment_ids);
                }
            } elseif ($theme->named_by === 'model' && ! isset($row['keywords'])) {
                $terms = Theme::nameTerms($theme->keywords);
            }
            $matches = KeywordMatches::for($theme, $terms);
            if (count($matches) !== count($terms)) {
                $this->unknown[] = $theme->id;
            }
            array_push($inputs, ...array_values($matches));
        }
        if ($inputs !== []) {
            $comments = Segment::query()->whereKey($inputs)->pluck('comment_id');
            abort_unless($comments->count() === count(array_unique($inputs)), 404);
            $this->comments = array_values(array_unique([...$this->comments, ...$comments]));
        }

        // Whole-source deletion also covers former members, even after an edit.
        if ($tool === Tool::GetComment) {
            $current = $current->where('named_by', 'model');
        }
        if ($current->isNotEmpty()) {
            $segments = ThemeAssignment::query()->whereIn('theme_id', $current->modelKeys())->select('segment_id');
            $members = Comment::query()->whereIn('id', Segment::query()->whereIn('id', $segments)->select('comment_id'));
            $this->sources = NestedLoops::without(fn () => $members->distinct()->pluck('source_id'))
                ->concat($current->pluck('departed_source_ids')->flatten())->all();
        }
    }

    public function record(int $run): void
    {
        if ($this->comments === [] && $this->versions === []) {
            return;
        }

        // A deletion between the read snapshot and this write must suppress the whole answer.
        DB::transaction(function () use ($run) {
            Tool::limitStatements();
            Workspace::query()->lock('for key share')->findOrFail(app(WorkspaceContext::class)->id());
            $byComment = Comment::query()->whereKey($this->comments)->pluck('source_id', 'id');
            abort_unless($byComment->count() === count($this->comments), 404);
            if ($this->versions !== []) {
                $versions = Theme::query()->whereKey(array_keys($this->versions))->pluck('version', 'id');
                abort_if(array_diff_assoc($this->versions, $versions->all()) !== [], 404);
            }
            $sources = $byComment->values()->concat($this->sources)->unique()->values();
            $locked = Source::query()->whereKey($sources->all())->orderBy('id')->lock('for key share')->pluck('id');
            abort_unless($locked->count() === $sources->count(), 404);
            AgentRun::query()->where('status', AgentRunStatus::Running)->lockForUpdate()->findOrFail($run);
            foreach ($locked as $source) {
                $read = AgentRunSource::query()->firstOrNew(['agent_run_id' => $run, 'source_id' => $source], ['comment_ids' => [], 'theme_ids' => []]);
                // Earlier reads named just the source, so they still cover all its comments.
                if ($read->comment_ids !== null) {
                    $seen = $byComment->filter(fn ($id) => $id === $source)->keys()->all();
                    $read->comment_ids = array_values(array_unique([...$read->comment_ids, ...$seen]));
                    $read->theme_ids = array_values(array_unique([...($read->theme_ids ?? []), ...$this->unknown]));
                }
                abort_unless($read->save(), 404);
            }
        });
    }
}
