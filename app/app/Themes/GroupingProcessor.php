<?php

namespace App\Themes;

use App\Analyst\AnalystCalls;
use App\Masking\MaskingClock;
use App\Models\AnalysisRun;
use App\Models\Segment;
use App\Models\Theme;
use App\Models\ThemeAssignment;
use App\Models\ThemeRule;
use App\Models\ThemeSuggestion;
use App\Models\Workspace;
use App\Support\WorkspaceLocks;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PhpAiBridge\Client;

/**
 * The grouping stage in one workspace. Each analysis run sends one request to the analyst's
 * `themes.group` task and stores its answer in one transaction under the workspace's lock, all or
 * nothing: assignments to existing themes, new themes with their keywords as their name, the
 * centres of the themes it touched, and the merges and splits it suggests, which nothing applies.
 * A run never changes an existing assignment. `assign` offers new segments to the existing
 * themes; `group`, the scheduled run, groups every unassigned segment once per pass.
 */
final readonly class GroupingProcessor
{
    public const string ASSIGN = 'assign';

    public const string GROUP = 'group';

    // What a call of run() ended with.
    public const string DONE = 'done';

    public const string MORE = 'more';

    public const string FAILED = 'failed';

    // The kinds of analysis run, by mode.
    public const array KINDS = [self::ASSIGN => 'themes_assign', self::GROUP => 'themes_group'];

    // Why a run failed, besides the analyst's codes (AnalystCalls): codes only.
    public const string NO_MODEL = 'no_embedding_model';

    public const string RULE_CONFLICT = 'rule_conflict';

    public const string SEARCH_BUDGET = 'search_budget';

    public const string ENGINE_UNAVAILABLE = 'engine_unavailable';

    public const string INVALID_ANSWER = 'analyst_invalid_answer';

    // Read and stored under different rules or another model: the next run reads again.
    public const string CHANGED = 'changed_meanwhile';

    // Failures a run on the queue cannot end by waiting: a person or a maintainer acts first.
    public const array FOR_A_PERSON = [AnalystCalls::NOT_CONFIGURED, AnalystCalls::REFUSED, self::RULE_CONFLICT, self::SEARCH_BUDGET, self::ENGINE_UNAVAILABLE];

    public const string TASK = 'themes.group';

    // The keywords that make a theme's name until it is named.
    private const int NAME_KEYWORDS = 3;

    public function __construct(private AnalystCalls $calls, private MaskingClock $clock, private WorkspaceLocks $locks) {}

    /**
     * Runs in the current workspace until no segment waits or the time is up.
     *
     * @param  float  $until  clock time after which no new request is started
     * @param  float  $deadline  clock time by which every wait for the analyst has ended
     * @param  int  $after  for `group`: the last segment this pass already offered
     * @param  int|null  $passStart  for `group`: the first run of this pass, once there is one
     * @return array{string, string|null, int, int|null} the outcome, a failure's code, the last segment offered, and the pass's first run
     */
    public function run(int $workspaceId, string $mode, float $until, float $deadline, int $after = 0, ?int $passStart = null): array
    {
        $taskTimeout = Config::integer('themes.task_timeout_ms');

        while (true) {
            if ($this->clock->now() >= $until || ! $this->calls->fits($deadline, AnalystCalls::callMs($taskTimeout))) {
                return [self::MORE, null, $after, $passStart];
            }

            $modelId = Workspace::query()->whereKey($workspaceId)->value('embedding_model_id');

            if (! is_int($modelId)) {
                return [self::DONE, null, $after, $passStart];
            }

            $request = ThemeRequest::next($mode, $modelId, $mode === self::GROUP ? $after : 0);

            if ($request === null) {
                return [self::DONE, null, $after, $passStart];
            }

            $started = now()->utc();
            $client = $this->calls->client();
            $answer = $client === null ? AnalystCalls::NOT_CONFIGURED : $this->ask($client, $workspaceId, $request, $taskTimeout, $deadline);
            [$runId, $failure] = is_string($answer)
                ? [$this->failed($mode, $request, $modelId, $started, $answer), $answer]
                : $this->store($workspaceId, $mode, $request, $modelId, $started, $answer, $passStart);

            if ($failure !== null) {
                Log::warning('Grouping failed.', ['workspace' => $workspaceId, 'mode' => $mode, 'reason' => $failure]);

                return [self::FAILED, $failure, $after, $passStart];
            }

            $passStart ??= $runId;
            $after = max($after, max($request->segmentIds));
        }
    }

    /**
     * @return array<string, mixed>|string the checked answer, or a failure's code
     */
    private function ask(Client $client, int $workspaceId, ThemeRequest $request, int $taskTimeout, float $deadline): array|string
    {
        $key = 'fa-themes-'.$workspaceId.'-'.Str::lower(Str::random(24));
        $result = $this->calls->call($client, self::TASK, $request->input, $taskTimeout, $key, $deadline);

        if (is_string($result)) {
            return $result;
        }

        return match ($result['outcome'] ?? null) {
            'grouped' => ThemeAnswer::check($result, $request) ?? self::INVALID_ANSWER,
            'rule_conflict' => ThemeAnswer::ruleOf($result) === null ? self::INVALID_ANSWER : ['outcome' => self::RULE_CONFLICT, 'rule' => ThemeAnswer::ruleOf($result)],
            'search_budget' => ThemeAnswer::ruleOf($result) === null ? self::INVALID_ANSWER : ['outcome' => self::SEARCH_BUDGET, 'rule' => ThemeAnswer::ruleOf($result)],
            'engine_unavailable' => self::ENGINE_UNAVAILABLE,
            default => self::INVALID_ANSWER,
        };
    }

    // The record of a run that stored nothing: its code, and how many segments it sent.
    private function failed(string $mode, ThemeRequest $request, int $modelId, Carbon $started, string $reason, ?int $rule = null): int
    {
        return AnalysisRun::query()->create([
            'kind' => self::KINDS[$mode],
            'settings' => self::settings($mode),
            'model_versions' => ['embed' => $modelId],
            'counts' => ['segments_sent' => count($request->segmentIds)] + ($rule === null ? [] : ['rule' => $rule]),
            'status' => 'failed',
            'reason' => $reason,
            'started_at' => $started,
            'finished_at' => now()->utc(),
        ])->id;
    }

    /**
     * The answer, in one transaction under the workspace's lock, after the workspace row, as
     * every writer takes them. A segment placed meanwhile keeps its theme, and a theme that was
     * closed meanwhile takes nothing.
     *
     * @param  array<string, mixed>  $answer
     * @return array{int, string|null} the run, and a failure's code
     */
    private function store(int $workspaceId, string $mode, ThemeRequest $request, int $modelId, Carbon $started, array $answer, ?int $passStart): array
    {
        if ($answer['outcome'] !== 'grouped') {
            $rule = is_int($answer['rule'] ?? null) ? $answer['rule'] : null;

            return [$this->failed($mode, $request, $modelId, $started, (string) $answer['outcome'], $rule), (string) $answer['outcome']];
        }

        /** @var array{assigned: list<array{int, int}>, new_themes: list<array{id: string, members: list<int>, keywords: list<array{term: string, weight: float}>}>, merges: list<array{string, string, float}>, splits: list<array{string, list<list<int>>}>, unassigned: int} $answer */
        $stored = DB::transaction(function () use ($workspaceId, $mode, $request, $modelId, $started, $answer, $passStart): ?array {
            $this->locks->workspace();

            if (Workspace::query()->whereKey($workspaceId)->value('embedding_model_id') !== $modelId || ThemeRequest::digest(ThemeRule::query()->orderBy('id')->get()->all()) !== $request->rulesSeen) {
                return null;
            }

            $run = AnalysisRun::query()->create([
                'kind' => self::KINDS[$mode],
                'settings' => self::settings($mode),
                'model_versions' => ['embed' => $modelId],
                'status' => 'succeeded',
                'started_at' => $started,
            ]);
            $free = array_flip(Segment::query()->whereIn('id', $request->segmentIds)->whereNotIn('id', ThemeAssignment::query()->select('segment_id'))->pluck('id')->all());
            $open = array_flip(Theme::query()->whereIn('status', [Theme::PROPOSED, Theme::ACTIVE])->pluck('id')->all());
            $touched = [];
            $placed = 0;

            foreach ($answer['assigned'] as [$segment, $theme]) {
                if (isset($free[$segment], $open[$theme])) {
                    $this->assign($segment, $theme, $run->id);
                    unset($free[$segment]);
                    $touched[$theme] = true;
                    $placed++;
                }
            }

            // The first grouping of a workspace makes its themes active; one before it makes them proposals.
            $status = $mode === self::GROUP && ! Theme::query()->where(fn ($query) => $query->whereNull('analysis_run_id')->orWhere('analysis_run_id', '<', $passStart ?? $run->id))->exists()
                ? Theme::ACTIVE : Theme::PROPOSED;
            $made = [];

            foreach ($answer['new_themes'] as $new) {
                $members = array_values(array_filter($new['members'], fn (int $segment): bool => isset($free[$segment])));

                if (count($members) < Config::integer('themes.min_group_size')) {
                    continue;
                }

                $theme = Theme::query()->create([
                    'name' => self::name($new['keywords']),
                    'keywords' => $new['keywords'],
                    'status' => $status,
                    'named_by' => 'model',
                    'analysis_run_id' => $run->id,
                ]);
                $made[$new['id']] = $theme->id;
                $touched[$theme->id] = true;

                foreach ($members as $segment) {
                    $this->assign($segment, $theme->id, $run->id);
                    unset($free[$segment]);
                    $placed++;
                }
            }

            $this->recentre(array_keys($touched), $modelId, $run->id);
            $suggested = $this->suggest($answer, $made, $open, $run->id);
            Segment::query()->whereIn('id', $request->segmentIds)->whereNull('theme_checked_at')->update(['theme_checked_at' => now()->utc()]);

            $run->update([
                'counts' => [
                    'segments_sent' => count($request->segmentIds),
                    'assigned' => $placed,
                    'unassigned' => count($free),
                    'new_themes' => count($made),
                    'suggestions' => $suggested,
                ],
                'finished_at' => now()->utc(),
            ]);

            return [$run->id];
        });

        if ($stored === null) {
            return [$this->failed($mode, $request, $modelId, $started, self::CHANGED), self::CHANGED];
        }

        return [$stored[0], null];
    }

    private function assign(int $segment, int $theme, int $runId): void
    {
        // The distance is set once the theme's centre includes this run's members.
        ThemeAssignment::query()->create(['segment_id' => $segment, 'theme_id' => $theme, 'distance' => 0.0, 'analysis_run_id' => $runId]);
    }

    /**
     * Each touched theme's centre: the mean of its members' vectors of the model; then the
     * distance of each segment this run placed from its theme's new centre.
     *
     * @param  list<int>  $themeIds
     */
    private function recentre(array $themeIds, int $modelId, int $runId): void
    {
        if ($themeIds === []) {
            return;
        }

        // Correlated on the theme's own workspace, so neither query reads another workspace's rows.
        Theme::query()->whereIn('id', $themeIds)->update([
            'centre' => DB::raw('(select avg(e.embedding) from theme_assignments ta join embeddings e on e.segment_id = ta.segment_id and e.workspace_id = ta.workspace_id and e.model_id = '.$modelId.' where ta.theme_id = themes.id and ta.workspace_id = themes.workspace_id)'),
            'centre_model_id' => $modelId,
        ]);
        ThemeAssignment::query()->where('analysis_run_id', $runId)->update([
            'distance' => DB::raw('(select e.embedding <=> t.centre from embeddings e join themes t on t.id = theme_assignments.theme_id and t.workspace_id = theme_assignments.workspace_id where e.segment_id = theme_assignments.segment_id and e.workspace_id = theme_assignments.workspace_id and e.model_id = '.$modelId.')'),
        ]);
    }

    /**
     * The merges and splits the run suggests, for themes that exist; nothing applies them.
     *
     * @param  array{merges: list<array{string, string, float}>, splits: list<array{string, list<list<int>>}>}  $answer
     * @param  array<string, int>  $made  the analyst's id of each new theme, to the theme stored
     * @param  array<int, int>  $open  the themes that were open when the run stored
     */
    private function suggest(array $answer, array $made, array $open, int $runId): int
    {
        $theme = fn (string $id): ?int => $made[$id] ?? (ctype_digit($id) && isset($open[(int) $id]) ? (int) $id : null);
        $count = 0;

        foreach ($answer['merges'] as [$one, $other, $distance]) {
            if ($theme($one) !== null && $theme($other) !== null) {
                ThemeSuggestion::query()->create(['analysis_run_id' => $runId, 'kind' => 'merge', 'theme_id' => $theme($one), 'other_theme_id' => $theme($other), 'distance' => $distance]);
                $count++;
            }
        }

        foreach ($answer['splits'] as [$one, $parts]) {
            if ($theme($one) !== null) {
                ThemeSuggestion::query()->create(['analysis_run_id' => $runId, 'kind' => 'split', 'theme_id' => $theme($one), 'parts' => $parts]);
                $count++;
            }
        }

        return $count;
    }

    /**
     * @param  list<array{term: string, weight: float}>  $keywords
     */
    private static function name(array $keywords): string
    {
        $terms = array_column(array_slice($keywords, 0, self::NAME_KEYWORDS), 'term');

        return $terms === [] ? 'Unnamed theme' : Str::limit(implode(', ', $terms), 250, '');
    }

    /**
     * @return array<string, int|string>
     */
    private static function settings(string $mode): array
    {
        return [
            'mode' => $mode,
            'engine' => Config::string('themes.engine'),
            'bound_millis' => (int) round(Config::float('themes.bound') * 1000),
            'min_group_size' => Config::integer('themes.min_group_size'),
            'groups' => Config::integer('themes.groups'),
        ];
    }
}
