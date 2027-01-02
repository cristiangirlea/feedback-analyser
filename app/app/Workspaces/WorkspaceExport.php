<?php

namespace App\Workspaces;

use App\Enums\RowStatus;
use App\Http\Present;
use App\Models\AgentRun;
use App\Models\Comment;
use App\Models\Draft;
use App\Models\ImportRow;
use App\Models\Question;
use App\Models\Segment;
use App\Models\Sentiment;
use App\Models\Source;
use App\Models\Theme;
use App\Models\ThemeAssignment;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Generator;
use Illuminate\Support\Arr;

final class WorkspaceExport
{
    private const int PAGE = 200;

    public static function write(ZipStream $zip): void
    {
        $zip->file('README.txt', [self::README."\n"]);
        $zip->file('workspace.jsonl', self::workspace());
        $zip->file('sources.jsonl', self::sources());
        $zip->file('comments.jsonl', self::comments());
        $zip->file('segments.jsonl', self::segments());
        $zip->file('themes.jsonl', self::themes());
        $zip->file('questions.jsonl', self::questions());
        $zip->file('investigations.jsonl', self::investigations());
    }

    /** @param array<string, mixed> $row */
    private static function line(array $row): string
    {
        return json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
    }

    /** @return Generator<int, string> */
    private static function workspace(): Generator
    {
        $fields = ['id', 'name', 'trend_factor', 'trend_minimum', 'retention_months'];
        $workspace = Workspace::query()->select($fields)->findOrFail(app(WorkspaceContext::class)->id());
        yield self::line(array_replace($workspace->only($fields), ['trend_factor' => (float) $workspace->trend_factor]));
    }

    /** @return Generator<int, string> */
    private static function sources(): Generator
    {
        $fields = ['id', 'name', 'created_at'];
        foreach (Source::query()->select($fields)->lazyById(self::PAGE) as $source) {
            yield self::line($source->only($fields));
        }
    }

    /** @return Generator<int, string> */
    private static function comments(): Generator
    {
        $comments = Comment::query()->with('spans')
            ->select('id', 'source_id', 'masked_text', 'commented_at', 'rating', 'language', 'labels', 'created_at', 'dedup_key');
        // Related rows are looked up by the ids of a page: a join would read them from the start for every page.
        foreach ($comments->lazyById(self::PAGE)->chunk(self::PAGE) as $page) {
            $scores = self::sentiments('comment_id', $page->pluck('id')->all());
            // The last one of a key wins, so the oldest row comes last.
            $imports = ImportRow::query()->whereIn('dedup_key', $page->pluck('dedup_key')->all())->where('status', RowStatus::Stored)
                ->orderByDesc('id')->pluck('import_id', 'dedup_key');
            foreach ($page as $comment) {
                yield self::line(Present::comment($comment, $imports->get($comment->dedup_key)) + ['sentiment' => $scores[$comment->id] ?? null]);
            }
        }
    }

    /**
     * @param  'comment_id'|'segment_id'  $of
     * @param  list<int>  $ids
     * @return array<int, array<string, mixed>>
     */
    private static function sentiments(string $of, array $ids): array
    {
        $rows = Sentiment::query()->ofCurrentModel()->whereIn($of, $ids)->get([$of, 'label', 'score', 'derived']);

        return $rows->keyBy($of)->map(fn (Sentiment $row) => $row->only(['label', 'score', 'derived']))->all();
    }

    /** @return Generator<int, string> */
    private static function segments(): Generator
    {
        $fields = ['id', 'comment_id', 'ordinal', 'start_offset', 'end_offset'];
        foreach (Segment::query()->select($fields)->lazyById(self::PAGE)->chunk(self::PAGE) as $page) {
            $ids = $page->pluck('id')->all();
            $scores = self::sentiments('segment_id', $ids);
            $themes = ThemeAssignment::query()->whereIn('segment_id', $ids)->pluck('theme_id', 'segment_id');
            foreach ($page as $segment) {
                yield self::line($segment->only($fields) + ['theme_id' => $themes->get($segment->id), 'sentiment' => $scores[$segment->id] ?? null]);
            }
        }
    }

    /** @return Generator<int, string> */
    private static function themes(): Generator
    {
        $fields = ['id', 'name', 'description', 'status', 'named_by', 'version', 'merged_into_id'];
        foreach (Theme::query()->select([...$fields, 'keywords'])->lazyById(self::PAGE) as $theme) {
            $keywords = array_map(fn (array $keyword) => Arr::only($keyword, ['term', 'weight']), $theme->keywords);
            yield self::line($theme->only($fields) + ['keywords' => $keywords]);
        }
    }

    /** @return Generator<int, string> */
    private static function questions(): Generator
    {
        $fields = ['id', 'masked_question', 'outcome', 'retrieval_mode', 'feedback', 'created_at'];
        $questions = Question::query()->select([...$fields, 'filters', 'answer', 'citations', 'check_results']);
        foreach ($questions->lazyById(self::PAGE)->chunk(self::PAGE) as $page) {
            $live = self::survivors($page->pluck('citations')->all());
            foreach ($page as $question) {
                yield self::line($question->only($fields) + [
                    'filters' => (object) Arr::except($question->filters, ['q']),
                    'answer' => $question->claimTexts(),
                    'citations' => self::citations($question->citations, $live),
                ]);
            }
        }
    }

    /** @return Generator<int, string> */
    private static function investigations(): Generator
    {
        $fields = ['id', 'theme_id', 'status', 'started_by', 'created_at', 'decision'];
        $draftFields = ['revision', 'status', 'type', 'text', 'reviewer_id', 'reviewed_at'];
        foreach (AgentRun::query()->select($fields)->lazyById(self::PAGE)->chunk(self::PAGE) as $page) {
            $drafts = Draft::query()->whereIn('agent_run_id', $page->pluck('id')->all())
                ->get([...$draftFields, 'agent_run_id', 'brief'])->keyBy('agent_run_id');
            $live = self::survivors($drafts->pluck('brief.evidence')->all());
            foreach ($page as $run) {
                $draft = $drafts->get($run->id);
                yield self::line($run->only($fields) + ['draft' => $draft === null ? null :
                    $draft->only($draftFields) + Arr::only($draft->brief ?? [], ['changed', 'cause_guess', 'doubt']) + [
                        'figures' => self::figures($draft->brief['figures'] ?? []),
                        'evidence' => self::citations($draft->brief['evidence'] ?? [], $live),
                    ]]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $figures
     * @return array<string, mixed>
     */
    private static function figures(array $figures): array
    {
        $counts = ['mentions', 'negative', 'mixed'];
        $result = Arr::only($figures, $counts);
        foreach (['first', 'second'] as $period) {
            $result[$period] = Arr::only($figures[$period] ?? [], [...$counts, 'from', 'to', 'comments', 'share']);
        }

        return $result;
    }

    /**
     * @param  iterable<array<int, array<string, mixed>>|null>  $lists
     * @return array<int, true>
     */
    private static function survivors(iterable $lists): array
    {
        $ids = [];
        foreach ($lists as $list) {
            foreach ($list ?? [] as $citation) {
                $ids[] = $citation['comment_id'];
            }
        }

        return array_fill_keys(Comment::query()->whereKey($ids)->pluck('id')->all(), true);
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  array<int, true>  $live
     * @return list<array<string, mixed>>
     */
    private static function citations(array $items, array $live): array
    {
        $rows = [];
        foreach ($items as $item) {
            $deleted = $item['quote'] === null || ! isset($live[$item['comment_id']]);
            $rows[] = Arr::only($item, ['claim', 'comment_id']) + ['quote' => $deleted ? null : $item['quote'], 'deleted' => $deleted];
        }

        return $rows;
    }

    private const string README = <<<'TEXT'
        Workspace export

        Open the files as UTF-8 text. Each line in a .jsonl file is one JSON object.
        Each id identifies a row in its own file. Times are UTC. Null means absent.
        People appear by account id alone. Masking can miss details. Keep this copy private.

        workspace.jsonl
        name is the workspace's own. trend_factor and trend_minimum are its
        settings for alerts: how far a theme's share has to rise above its last
        four weeks, and how many mentions it needs. retention_months is the age at
        which its comments are deleted. Null means never.

        sources.jsonl
        name identifies the source. created_at is when it was added.

        comments.jsonl
        source_id links to sources. import_id identifies the first import that stored
        the comment, if known. Import reports are outside this archive.
        masked_text is the stored comment. Each of its spans has a start, end and
        label for a masked part. Offsets count Unicode code points from zero and
        exclude the end. commented_at is the source date. created_at is the time
        of storage. rating and language come from the source. labels maps column
        names to values. sentiment gives the current model's label and score.
        derived says whether the label came from the segments.

        segments.jsonl
        comment_id links to comments. ordinal counts parts from zero. start_offset
        and end_offset locate the part in masked_text, just like a span. sentiment
        has the same fields as above. theme_id links to themes. Null means unassigned.
        Follow both ids to find every comment in a theme.

        themes.jsonl
        name and description describe the theme. Each entry in keywords has a term
        and its weight. named_by says whether a person or a model named it.
        status is its current state. version counts revisions. merged_into_id links
        a merged theme to its destination.

        questions.jsonl
        masked_question is the stored question. created_at is when it was asked.
        filters names what the search was limited to, such as a source or dates.
        unmatched_language marks a language that no comment had.
        retrieval_mode says how comments were found. outcome gives the result.
        answer lists the claims in order. A refusal has none. feedback is the rating.
        Each entry in citations links a claim (counting from zero) to a comment_id
        and a quote. If deleted is true the quote is null and the id may no longer exist.

        investigations.jsonl
        theme_id links to themes. started_by is the account that began the investigation
        at created_at. status gives its state. decision records approval or rejection.
        draft holds the latest revision, its status, type and text. reviewer_id and
        reviewed_at record who decided and when. changed describes the change.
        cause_guess suggests a reason. doubt flags disagreement. evidence holds
        citations as above, without a claim number.
        figures counts comments mentioning the theme (mentions), those with negative
        sentiment (negative) and those with conflicting labels (mixed). first and
        second give those counts for each period, its dates (from and to), total
        comments and the share mentioning the theme.
        TEXT;
}
