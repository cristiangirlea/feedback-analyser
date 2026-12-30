<?php

namespace App\Jobs;

use App\Models\Alert;
use App\Models\AnalysisRun;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use App\Support\WorkspaceLocks;
use App\Trends\Trend;
use App\Trends\TrendReadiness;
use App\Trends\WeeklyCounts;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Throwable;

final class TrendWorkspaceJob extends WorkspaceJob
{
    private const int WEEKS = 4;

    public int $tries = 3;

    public int $timeout = 30;

    public static function dispatchAfterCommit(int $workspaceId): void
    {
        $job = new self($workspaceId);
        app(DispatchGuard::class)->check($job);
        DB::afterCommit(function () use ($workspaceId, $job): void {
            try {
                app(WorkspaceContext::class)->run($workspaceId, fn () => Bus::dispatch($job));
            } catch (Throwable $e) {
                // A synchronous failure must not turn a committed edit into a failed request.
                report($e);
            }
        });
    }

    public function handle(): void
    {
        if ($this->workspaceId === null || $this->workspaceId !== app(WorkspaceContext::class)->id()) {
            return;
        }

        $started = now()->utc();
        DB::transaction(function () use ($started): void {
            $this->limit();
            app(WorkspaceLocks::class)->workspace();
            $now = CarbonImmutable::now('UTC');
            $last = WeeklyCounts::latest($now);
            if ($last === null) {
                return;
            }

            $workspace = Workspace::query()->findOrFail($this->workspaceId);
            if (TrendReadiness::processing($workspace)) {
                return;
            }

            $stored = $this->judge($workspace, $last, $now);
            if ($stored > 0) {
                AnalysisRun::query()->create(['kind' => 'trend', 'status' => 'succeeded', 'counts' => ['alerts' => $stored], 'started_at' => $started, 'finished_at' => now()->utc()]);
            }
        });
    }

    private function limit(): void
    {
        // A query must return control to the worker before its alarm.
        DB::select("select set_config('statement_timeout', ?, true), set_config('lock_timeout', ?, true)", [
            (string) ($this->timeout * 500), (string) ($this->timeout * 250),
        ]);
    }

    private function judge(Workspace $workspace, CarbonImmutable $last, CarbonImmutable $now): int
    {
        if ($last->addWeek()->gt($now)) {
            $last = $last->subWeek();
        }
        $first = WeeklyCounts::firstWeek($last->subWeeks(self::WEEKS - 1));
        $counts = WeeklyCounts::read($first->subWeeks(Trend::BASELINE), $last);
        $existing = Alert::query()->whereBetween('week_start', [$first->toDateString(), $last->toDateString()])
            ->get(['theme_id', 'week_start'])->groupBy('theme_id')->map(fn ($rows) => $rows->keyBy('week_start'));
        $stored = 0;
        foreach ($counts->mentionedThemes() as $theme) {
            for ($week = $first; $week->lte($last); $week = $week->addWeek()) {
                $date = $week->toDateString();
                $numbers = $counts->week($theme, $week);
                if ($numbers['mentions'] < $workspace->trend_minimum || isset($existing[$theme][$date])) {
                    continue;
                }
                $trend = Trend::forWeek($counts, $theme, $week);
                if ($trend->rises($workspace->trend_factor)) {
                    Alert::query()->create([
                        'theme_id' => $theme,
                        'week_start' => $date,
                        'figures' => [
                            'mentions' => $numbers['mentions'],
                            'comments' => $numbers['comments'],
                            'share' => $numbers['share'],
                            'factor' => (float) $workspace->trend_factor,
                            'minimum' => $workspace->trend_minimum,
                        ] + $trend->figures(),
                    ]);
                    $stored++;
                }
            }
        }

        return $stored;
    }
}
