<?php

namespace App\Themes;

use App\Analyst\AnalystCalls;
use App\Jobs\GroupWorkspaceJob;
use App\Masking\MaskingClock;
use App\Models\AnalysisRun;
use App\Models\Segment;
use App\Models\Theme;
use App\Models\ThemeAssignment;
use App\Models\ThemeExemplar;
use App\Models\Workspace;
use App\Support\WorkspaceLocks;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class NamingProcessor
{
    public const string KIND = 'themes_name';

    public const string INVALID = 'model_invalid_answer';

    private const array HOLD = ['model_not_configured', 'model_unavailable', AnalystCalls::NOT_CONFIGURED, AnalystCalls::UNAVAILABLE];

    private const array CHARGE = [
        self::INVALID, 'model_refused', 'model_slow', 'model_failed',
        AnalystCalls::REFUSED, AnalystCalls::SLOW, AnalystCalls::FAILED,
    ];

    public function __construct(private AnalystCalls $calls, private MaskingClock $clock, private WorkspaceLocks $locks) {}

    /** @return Builder<Theme> */
    public static function waiting(): Builder
    {
        return Theme::query()->whereIn('status', Theme::OPEN)->where('named_by', 'model')
            ->where('model_named', false)->where('naming_failures', '<', 3)
            ->whereIn('id', ThemeAssignment::query()->select('theme_id'));
    }

    public static function held(): bool
    {
        $last = AnalysisRun::query()->where('kind', self::KIND)->latest('id')->first();

        return $last !== null && in_array($last->reason, self::HOLD, true)
            && $last->finished_at?->gt(now()->utc()->subMinutes(ThemesSchedule::HOLD_MINUTES)) === true;
    }

    // A delay means another job is needed, including zero for an immediate continuation.
    public function run(int $workspaceId, float $until, float $deadline): ?int
    {
        if (self::held()) {
            return null;
        }
        $timeout = Config::integer('themes.name_task_timeout_ms');
        while ($this->clock->now() < $until && $this->calls->fits($deadline, AnalystCalls::callMs($timeout))) {
            $theme = self::waiting()->orderBy('naming_failures')->orderBy('id')->first();
            if ($theme === null) {
                return null;
            }

            $model = Workspace::query()->findOrFail($workspaceId)->embedding_model_id;
            $segments = self::examples($theme, $model);
            $input = ['keywords' => array_column($theme->keywords, 'term'), 'segments' => $segments];
            if ($segments === []) {
                return GroupWorkspaceJob::RETRY_SECONDS;
            }
            if ($this->clock->now() >= $until || ! $this->calls->fits($deadline, AnalystCalls::callMs($timeout))) {
                return 0;
            }
            $started = now()->utc();
            $client = $this->calls->client();
            $answer = $client === null ? AnalystCalls::NOT_CONFIGURED : $this->calls->call(
                $client, 'themes.name', $input, $timeout, 'fa-name-'.$workspaceId.'-'.Str::random(24), $deadline,
            );
            $ids = array_column($segments, 'id');
            $checked = is_array($answer) ? ThemeName::answer($answer, $ids) : $answer;
            $failure = $this->store($theme, $ids, $checked, $started, $deadline);
            if (in_array($failure, self::HOLD, true)) {
                return null;
            }
            if ($failure !== null && ! in_array($failure, [self::INVALID, 'model_refused', AnalystCalls::REFUSED], true)) {
                return GroupWorkspaceJob::RETRY_SECONDS;
            }
        }

        return self::waiting()->exists() ? 0 : null;
    }

    /** @return list<array{id: string, text: string}> */
    private static function examples(Theme $theme, ?int $model): array
    {
        $query = Segment::query()->whereIn('segments.id', ThemeAssignment::query()->where('theme_id', $theme->id)->select('segment_id'));
        if ($model !== null && $theme->centre_model_id === $model && $theme->centre !== null) {
            $query->leftJoin('embeddings', function ($join) use ($model): void {
                $join->on('embeddings.workspace_id', '=', 'segments.workspace_id')
                    ->on('embeddings.segment_id', '=', 'segments.id')->where('embeddings.model_id', $model);
            })->orderByRaw('embeddings.embedding <=> ?::vector nulls last', [$theme->centre]);
        }

        return $query->orderBy('segments.id')->limit(8)->get(['segments.id', 'segments.masked_text'])
            ->map(fn (Segment $row): array => ['id' => (string) $row->id, 'text' => mb_substr($row->masked_text, 0, 500, 'UTF-8')])->all();
    }

    /** @param list<string> $ids
     * @param  array{name: string, description: string, exemplars: list<string>, model?: string}|string  $answer
     */
    private function store(Theme $theme, array $ids, array|string $answer, Carbon $started, float $deadline): ?string
    {
        return DB::transaction(function () use ($theme, $ids, $answer, $started, $deadline): ?string {
            GroupingProcessor::limit($deadline);
            $this->locks->workspace();
            GroupingProcessor::limit($deadline);
            $current = self::waiting()->where('version', $theme->version)->find($theme->id);
            $failure = is_string($answer) ? $answer : null;
            $stored = 0;
            if ($current === null || ThemeAssignment::query()->where('theme_id', $theme->id)->whereIn('segment_id', $ids)->count() !== count($ids)) {
                $failure = GroupingProcessor::CHANGED;
            } elseif (in_array($failure, self::CHARGE, true)) {
                $current->increment('naming_failures');
            } elseif (is_array($answer)) {
                $current->naming_segment_ids = array_map(intval(...), $ids);
                if (! $current->update(['name' => $answer['name'], 'description' => $answer['description'], 'model_named' => true, 'naming_failures' => 0])) {
                    throw new \LogicException('The theme name could not be saved.');
                }
                foreach ($answer['exemplars'] as $id) {
                    ThemeExemplar::query()->create(['theme_id' => $theme->id, 'segment_id' => (int) $id]);
                    $stored++;
                }
            }

            AnalysisRun::query()->create([
                'kind' => self::KIND,
                'status' => $failure === null ? 'succeeded' : 'failed',
                'reason' => $failure,
                'counts' => ['segments_sent' => count($ids), 'exemplars' => $stored],
                'model_versions' => isset($answer['model']) ? ['name' => $answer['model']] : [],
                'started_at' => $started,
                'finished_at' => now()->utc(),
            ]);

            return $failure;
        });
    }
}
