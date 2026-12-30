<?php

namespace App\Themes;

use App\Analyst\AnalystCalls;
use App\Jobs\TrendWorkspaceJob;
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

    // A changed decision snapshot sends the whole batch back.
    public const string CHANGED = 'changed_meanwhile';

    // Failures a run on the queue cannot end by waiting: a person or a maintainer acts first.
    public const array FOR_A_PERSON = [AnalystCalls::NOT_CONFIGURED, AnalystCalls::REFUSED, self::RULE_CONFLICT, self::SEARCH_BUDGET, self::ENGINE_UNAVAILABLE];

    public const string TASK = 'themes.group';

    public function __construct(private AnalystCalls $calls, private MaskingClock $clock, private WorkspaceLocks $locks) {}

    /**
     * Runs in the current workspace until no segment waits or the time is up.
     *
     * @param  float  $until  clock time after which no new request is started
     * @param  float  $deadline  clock time by which every wait for the analyst has ended
     * @param  int  $after  the highest segment id already offered
     * @param  int|null  $passStart  the first run of this pass, once there is one
     * @return array{string, string|null, int, int|null} the outcome, a failure's code, the last segment offered, and the pass's first run
     */
    public function run(int $workspaceId, string $mode, float $until, float $deadline, int $after = 0, ?int $passStart = null, bool $queued = false, bool $scheduled = false): array
    {
        $taskTimeout = Config::integer('themes.task_timeout_ms');
        $workspace = Workspace::query()->findOrFail($workspaceId);
        if ($queued && $scheduled && isset($workspace->theme_passes[$mode])) {
            $workspace = $this->extendPass($workspaceId, $mode, $deadline);
        }
        $modelId = $workspace->embedding_model_id;
        if ($modelId === null) {
            return [self::DONE, null, $after, $passStart];
        }

        $saved = $queued ? ($workspace->theme_passes[$mode] ?? null) : null;
        if ($saved !== null && $saved['model'] === $modelId) {
            $after = $saved['after'];
            $passStart = $saved['first'];
        }
        $upper = $saved['upper'] ?? (int) Segment::query()->max('id');

        $retries = 0;
        $retryBatch = null;
        while (true) {
            if ($this->clock->now() >= $until || ! $this->calls->fits($deadline, AnalystCalls::callMs($taskTimeout))) {
                return [self::MORE, null, $after, $passStart];
            }

            $request = $retryBatch ?? ThemeRequest::next($mode, $modelId, $after, $upper, $passStart);
            $retryBatch = null;

            if ($request === null) {
                return [self::DONE, null, $after, $passStart];
            }

            $started = now()->utc();
            $client = $this->calls->client();
            $answer = $client === null ? AnalystCalls::NOT_CONFIGURED : $this->ask($client, $workspaceId, $request, $taskTimeout, $deadline);
            [$runId, $failure] = is_string($answer)
                ? [$this->failed($mode, $request, $modelId, $started, $answer, $deadline), $answer]
                : $this->store($workspaceId, $mode, $request, $modelId, $started, $answer, $passStart, $after, $upper, $queued, $deadline);

            if ($failure === self::CHANGED && $retries < 3 && $this->clock->now() < $until
                && $this->calls->fits($deadline, AnalystCalls::callMs($taskTimeout))
                && Workspace::query()->findOrFail($workspaceId)->embedding_model_id === $modelId) {
                $retryBatch = ThemeRequest::recheck($mode, $modelId, $request->segmentIds, $passStart);
                $retries++;

                continue;
            }
            if ($failure !== null) {
                Log::warning('Grouping failed.', ['workspace' => $workspaceId, 'mode' => $mode, 'reason' => $failure]);

                return [self::FAILED, $failure, $after, $passStart];
            }

            $retries = 0;
            $passStart ??= $runId;
            $after = max($after, max($request->segmentIds));
        }
    }

    // A retry needs the new bound even if the first batch stores nothing.
    private function extendPass(int $workspaceId, string $mode, float $deadline): Workspace
    {
        return DB::transaction(function () use ($workspaceId, $mode, $deadline): Workspace {
            self::limit($deadline);
            $this->locks->workspace();
            self::limit($deadline);
            $workspace = Workspace::query()->findOrFail($workspaceId);
            $passes = $workspace->theme_passes;
            if (isset($passes[$mode])) {
                $highest = (int) Segment::query()->max('id');
                if ($highest > $passes[$mode]['upper']) {
                    $passes[$mode]['upper'] = $highest;
                    $workspace->theme_passes = $passes;
                    $workspace->save();
                }
            }

            return $workspace;
        });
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

    public static function limit(float $deadline): void
    {
        $remaining = (int) floor(($deadline - app(MaskingClock::class)->now()) * 1000);
        if ($remaining < 1) {
            throw new \RuntimeException('Grouping deadline reached.');
        }
        DB::select("select set_config('statement_timeout', ?, true), set_config('idle_in_transaction_session_timeout', ?, true)", [(string) $remaining, (string) $remaining]);
    }

    // The record of a run that stored nothing: its code, and how many segments it sent.
    private function failed(string $mode, ThemeRequest $request, int $modelId, Carbon $started, string $reason, float $deadline, ?int $rule = null): int
    {
        return DB::transaction(function () use ($mode, $request, $modelId, $started, $reason, $deadline, $rule): int {
            self::limit($deadline);
            $this->locks->workspace();
            self::limit($deadline);
            $elsewhere = ThemeAssignment::query()->whereIn('segment_id', $request->segmentIds)->count();

            return AnalysisRun::query()->create([
                'kind' => self::KINDS[$mode],
                'settings' => self::settings($mode),
                'model_versions' => ['embed' => $modelId],
                'counts' => ['segments_sent' => count($request->segmentIds)] + ($elsewhere > 0 ? ['assigned_elsewhere' => $elsewhere] : []) + ($rule === null ? [] : ['rule' => $rule]),
                'status' => 'failed',
                'reason' => $reason,
                'started_at' => $started,
                'finished_at' => now()->utc(),
            ])->id;
        });
    }

    /**
     * The answer, in one transaction under the workspace's lock, after the workspace row, as
     * every writer takes them. A changed decision snapshot sends the whole batch back.
     *
     * @param  array<string, mixed>  $answer
     * @return array{int, string|null} the run, and a failure's code
     */
    private function store(int $workspaceId, string $mode, ThemeRequest $request, int $modelId, Carbon $started, array $answer, ?int $passStart, int $after, int $upper, bool $queued, float $deadline): array
    {
        if ($answer['outcome'] !== 'grouped') {
            $rule = is_int($answer['rule'] ?? null) ? $answer['rule'] : null;

            return [$this->failed($mode, $request, $modelId, $started, (string) $answer['outcome'], $deadline, $rule), (string) $answer['outcome']];
        }

        /** @var array{assigned: list<array{int, int}>, new_themes: list<array{id: string, members: list<int>, keywords: list<array{term: string, weight: float}>}>, merges: list<array{string, string, float}>, splits: list<array{string, list<list<int>>}>, unassigned: int} $answer */
        $stored = DB::transaction(function () use ($workspaceId, $mode, $request, $modelId, $started, $answer, $passStart, $after, $upper, $queued, $deadline): ?array {
            self::limit($deadline);
            $this->locks->workspace();
            self::limit($deadline);

            $workspace = Workspace::query()->findOrFail($workspaceId);
            $current = ThemeRequest::recheck($mode, $modelId, $request->segmentIds, $passStart);
            if ($workspace->embedding_model_id !== $modelId || $current?->input !== $request->input || $current->rulesSeen !== $request->rulesSeen || $current->versions !== $request->versions) {
                return null;
            }

            self::limit($deadline);
            $run = AnalysisRun::query()->create([
                'kind' => self::KINDS[$mode],
                'settings' => self::settings($mode),
                'model_versions' => ['embed' => $modelId],
                'status' => 'succeeded',
                'started_at' => $started,
            ]);
            $open = array_flip(Theme::query()->whereIn('id', array_column($request->input['themes'], 'id'))->whereIn('status', [Theme::PROPOSED, Theme::ACTIVE])->pluck('id')->all());
            $placed = 0;

            foreach ($answer['assigned'] as [$segment, $theme]) {
                if (isset($open[$theme])) {
                    $this->assign($segment, $theme, $run->id);
                    $placed++;
                }
            }

            // The first grouping of a workspace makes its themes active; one before it makes them proposals.
            $status = $mode === self::GROUP && ! Theme::query()->where(fn ($query) => $query->whereNull('analysis_run_id')->orWhere('analysis_run_id', '<', $passStart ?? $run->id))->exists()
                ? Theme::ACTIVE : Theme::PROPOSED;
            $made = [];

            foreach ($answer['new_themes'] as $new) {
                $members = $new['members'];

                if (count($members) < Config::integer('themes.min_group_size')) {
                    continue;
                }

                $theme = Theme::query()->create([
                    'name' => Theme::nameFrom($new['keywords']),
                    'keywords' => $new['keywords'],
                    'status' => $status,
                    'named_by' => 'model',
                    'analysis_run_id' => $run->id,
                ]);
                $made[$new['id']] = $theme->id;

                foreach ($members as $segment) {
                    $this->assign($segment, $theme->id, $run->id);
                    $placed++;
                }
            }

            self::limit($deadline);
            ThemeCentres::placed($modelId, $run->id);
            self::limit($deadline);
            $suggested = $this->suggest($answer, $made, $open, $run->id);
            Segment::query()->whereIn('id', $request->segmentIds)->whereRaw('theme_checked_model_id is distinct from ?', [$modelId])->update(['theme_checked_model_id' => $modelId, 'theme_checked_at' => now()->utc()]);

            if ($mode === self::GROUP) {
                Segment::query()->whereIn('id', $request->segmentIds)->update(['theme_group_pass_id' => $passStart ?? $run->id]);
            }
            if ($queued) {
                $passes = $workspace->theme_passes ?? [];
                $passes[$mode] = ['after' => max($after, max($request->segmentIds)), 'first' => $passStart ?? $run->id, 'upper' => $upper, 'model' => $modelId];
                $workspace->theme_passes = $passes;
                $workspace->save();
            }

            $run->update([
                'counts' => [
                    'segments_sent' => count($request->segmentIds),
                    'assigned' => $placed,
                    'unassigned' => count($request->segmentIds) - $placed,
                    'new_themes' => count($made),
                    'suggestions' => $suggested,
                ],
                'finished_at' => now()->utc(),
            ]);

            if ($placed > 0) {
                TrendWorkspaceJob::afterChange($workspaceId);
            }

            return [$run->id];
        });

        if ($stored === null) {
            return [$this->failed($mode, $request, $modelId, $started, self::CHANGED, $deadline), self::CHANGED];
        }

        return [$stored[0], null];
    }

    private function assign(int $segment, int $theme, int $runId): void
    {
        ThemeAssignment::query()->create(['segment_id' => $segment, 'theme_id' => $theme, 'distance' => null, 'analysis_run_id' => $runId]);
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

        $apart = $answer['merges'] === [] ? [] : self::separatedThemes();
        foreach ($answer['merges'] as [$one, $other, $distance]) {
            if ($theme($one) !== null && $theme($other) !== null) {
                $first = min($theme($one), $theme($other));
                $second = max($theme($one), $theme($other));
                if (isset($apart[$first][$second])) {
                    continue;
                }
                ThemeSuggestion::query()->updateOrCreate(
                    ['kind' => 'merge', 'theme_id' => $first, 'other_theme_id' => $second],
                    ['analysis_run_id' => $runId, 'distance' => $distance],
                );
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

    /** @return array<int, array<int, true>> */
    private static function separatedThemes(): array
    {
        $apart = [];
        foreach (ThemeRule::query()->where('kind', ThemeRule::CANNOT_LINK)->cursor() as $rule) {
            $assignments = ThemeAssignment::query()->whereIntegerInRaw('segment_id', $rule->segmentIds())->pluck('theme_id', 'segment_id')->all();
            $seen = [];
            foreach ($rule->groups as $group) {
                $themes = array_unique(array_intersect_key($assignments, array_flip($group)));
                foreach ($themes as $theme) {
                    foreach ($seen as $other) {
                        $apart[min($theme, $other)][max($theme, $other)] = true;
                    }
                }
                $seen = [...$seen, ...$themes];
            }
        }

        return $apart;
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
