<?php

namespace App\Http\Controllers;

use App\Comments\CommentFilter;
use App\Comments\ListQuery;
use App\Models\Alert;
use App\Models\Theme;
use App\Trends\ThemeBoard;
use App\Trends\Trend;
use App\Trends\TrendReadiness;
use App\Trends\WeeklyCounts;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class TrendController extends Controller
{
    public function board(Request $request, string $workspace): JsonResponse
    {
        return $this->snapshot(function () use ($request): JsonResponse {
            $current = $this->currentWorkspace();
            Gate::authorize('view', $current);
            $query = ListQuery::fromRequest($request);
            $filter = CommentFilter::fromQuery($query, board: true);
            [$size, $cursor] = $this->pageSizeAndCursor($query->values());

            return response()->json(ThemeBoard::read($current, $filter, $size, $cursor));
        });
    }

    public function show(Request $request, string $workspace, string $theme): JsonResponse
    {
        return $this->snapshot(function () use ($request, $theme): JsonResponse {
            $found = Theme::query()->findOrFail((int) $theme, ['id', 'name', 'status']);
            $current = $this->currentWorkspace();
            Gate::authorize('view', $current);
            $given = Validator::make($request->query(), ['weeks' => ['sometimes', 'integer', 'between:1,52']])->validate();
            $length = (int) ($given['weeks'] ?? 12);
            $now = CarbonImmutable::now('UTC');
            $last = WeeklyCounts::latest($now);
            $data = ['theme' => $found->only(['id', 'name', 'status']), 'weeks' => [], 'alerts' => [], 'processing' => TrendReadiness::processing($current)];
            if ($last === null) {
                return response()->json(['data' => $data]);
            }

            $first = $last->subWeeks($length - 1);
            $counts = WeeklyCounts::read($first->subWeeks(Trend::BASELINE), $last, [$found->id], asOf: $now);
            for ($week = $first; $week->lte($last); $week = $week->addWeek()) {
                $data['weeks'][] = [
                    'week_start' => $week->toDateString(),
                    'finished' => $week->addWeek()->lte($now),
                ] + $counts->week($found->id, $week) + Trend::forWeek($counts, $found->id, $week)->figures();
            }
            $data['alerts'] = Alert::query()->where('theme_id', $found->id)
                ->whereBetween('week_start', [$first->toDateString(), $last->toDateString()])
                ->orderByDesc('week_start')->get()->map(self::present(...))->all();

            return response()->json(['data' => $data]);
        });
    }

    /** @return array<string, mixed> */
    private static function present(Alert $alert): array
    {
        return $alert->only(['id', 'week_start', 'figures']);
    }

    public function index(Request $request): JsonResponse
    {
        return $this->snapshot(fn () => $this->alerts($request));
    }

    private function alerts(Request $request): JsonResponse
    {
        $current = $this->currentWorkspace();
        Gate::authorize('view', $current);
        $given = Validator::make($request->query(), [
            'status' => ['sometimes', 'string', Rule::in([...Theme::OPEN, Theme::MERGED, Theme::ARCHIVED])],
        ])->validate();
        [$size, $encoded] = $this->pageSizeAndCursor($request->query());
        $themes = Theme::query()->select('id', 'name', 'status')->whereIn('status', isset($given['status']) ? [$given['status']] : Theme::OPEN);
        $query = Alert::query()->joinSub($themes, 'visible', 'visible.id', '=', 'alerts.theme_id')
            ->select('alerts.id', 'alerts.theme_id', 'week_start', 'figures', 'visible.name', 'visible.status');
        if ($encoded !== null) {
            $cursor = Cursor::fromEncoded($encoded)?->toArray() ?? [];
            if (count($cursor) !== 3 || ($cursor['_pointsToNextItems'] ?? null) !== true || ! is_int($cursor['id'] ?? null)
                || ! is_string($cursor['week_start'] ?? null) || ! preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $cursor['week_start'])
                || ! checkdate((int) substr($cursor['week_start'], 5, 2), (int) substr($cursor['week_start'], 8), (int) substr($cursor['week_start'], 0, 4))) {
                throw ValidationException::withMessages(['cursor' => ['The cursor is not one this list gave out.']]);
            }
            $query->whereRaw('(week_start, alerts.id) < (?, ?)', [$cursor['week_start'], $cursor['id']]);
        }

        $rows = $query->orderByDesc('week_start')->orderByDesc('alerts.id')->limit($size + 1)->get();
        $page = $rows->take($size);
        $last = $page->last();
        $next = $last !== null && $rows->count() > $size
            ? (new Cursor($last->only(['week_start', 'id']), true))->encode()
            : null;

        return response()->json([
            'data' => $page->map(fn (Alert $alert) => self::present($alert) + [
                'theme' => ['id' => $alert->theme_id, 'name' => $alert->name, 'status' => $alert->status],
            ])->all(),
            'meta' => ['processing' => TrendReadiness::processing($current), 'per_page' => $size, 'next_cursor' => $next],
        ]);
    }
}
