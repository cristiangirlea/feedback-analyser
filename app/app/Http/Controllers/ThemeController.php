<?php

namespace App\Http\Controllers;

use App\Bridge\BridgeCalls;
use App\Masking\Masker;
use App\Masking\MaskingClock;
use App\Masking\MaskOutcome;
use App\Masking\MemorySubmissions;
use App\Models\Segment;
use App\Models\Theme;
use App\Models\ThemeAssignment;
use App\Models\ThemeExemplar;
use App\Models\ThemeSuggestion;
use App\Support\Audit;
use App\Support\RequestBody;
use App\Themes\ThemeEdits;
use App\Themes\ThemeName;
use App\Themes\ThemeSplit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class ThemeController extends Controller
{
    /** @return Builder<Theme> */
    private static function themes(): Builder
    {
        return Theme::query()->select(['id', 'status', 'name', 'keywords', 'description', 'named_by', 'version', 'merged_into_id'])
            ->selectSub(ThemeAssignment::query()->whereColumn('theme_id', 'themes.id')->selectRaw('count(*)'), 'member_count');
    }

    /** @return array<string, mixed> */
    private static function present(Theme $theme): array
    {
        return $theme->only(['id', 'status', 'name', 'keywords', 'description', 'named_by', 'version', 'merged_into_id', 'member_count']);
    }

    /** @return array<string, mixed> */
    private static function segment(Segment $segment): array
    {
        return $segment->only(['id', 'comment_id', 'masked_text']);
    }

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('view', $this->currentWorkspace());
        $query = self::themes();
        if ($request->query->has('status')) {
            $status = $request->query('status');
            if (! in_array($status, [...Theme::OPEN, Theme::ARCHIVED, Theme::MERGED], true)) {
                ThemeEdits::refuse('invalid_status');
            }
            $query->where('status', $status);
        }

        return $this->page($request, $query, 'id', self::present(...), counted: (clone $query)->select([]));
    }

    private function find(string $theme): Theme
    {
        $found = self::themes()->find((int) $theme);
        if ($found === null) {
            throw new NotFoundHttpException;
        }
        Gate::authorize('view', $this->currentWorkspace());

        return $found;
    }

    public function show(string $workspace, string $theme): JsonResponse
    {
        $found = $this->find($theme);
        $examples = Segment::query()->whereIn('id', ThemeExemplar::query()->where('theme_id', $found->id)->select('segment_id'))
            ->orderBy('id')->get()->map(self::segment(...));
        $suggestions = ThemeSuggestion::query()->where(fn ($q) => $q->where('theme_id', $found->id)->orWhere('other_theme_id', $found->id))
            ->whereIn('theme_id', Theme::query()->whereIn('status', Theme::OPEN)->select('id'))
            ->where(fn ($q) => $q->whereNull('other_theme_id')->orWhereIn('other_theme_id', Theme::query()->whereIn('status', Theme::OPEN)->select('id')))
            ->orderBy('id')->get(['id', 'kind', 'theme_id', 'other_theme_id', 'distance', 'parts']);

        return response()->json(['data' => self::present($found) + ['exemplars' => $examples, 'suggestions' => $suggestions]]);
    }

    public function segments(Request $request, string $workspace, string $theme): JsonResponse
    {
        $found = $this->find($theme);
        $query = Segment::query()->whereIn('id', ThemeAssignment::query()->where('theme_id', $found->id)->select('segment_id'));

        return $this->page($request, $query, 'id', self::segment(...), counted: clone $query);
    }

    public function preview(Request $request, string $workspace, string $theme): JsonResponse
    {
        $found = $this->find($theme);
        $groups = $request->query('groups', '2');
        if (! is_string($groups) || ! in_array((string) $groups, ['2', '3', '4', '5'], true)) {
            ThemeEdits::refuse('invalid_groups');
        }
        ThemeEdits::open($found->id, $found->version);
        $parts = ThemeSplit::preview($found->id, (int) $groups);
        ThemeEdits::open($found->id, $found->version);

        return response()->json(['data' => ['version' => $found->version, 'groups' => $parts]]);
    }

    public function edit(Request $request, string $workspace, string $theme, string $action): JsonResponse
    {
        $found = $this->find($theme);
        Gate::authorize('editThemes', $this->currentWorkspace());
        $body = RequestBody::of($request);
        $version = self::id($body['version'] ?? null);
        $target = in_array($action, ['merge', 'move'], true) ? self::id($body['into'] ?? null) : null;
        $targetVersion = $target === null ? null : self::id($body['into_version'] ?? null);
        $parts = match ($action) {
            'split' => self::parts($body['groups'] ?? null),
            'move' => self::parts([$body['segments'] ?? null]),
            default => [],
        };
        $suggestion = isset($body['suggestion_id']) ? self::id($body['suggestion_id']) : null;
        $name = null;
        if ($action === 'rename') {
            ThemeEdits::open($found->id, $version);
            // Read the original JSON before the framework trims line breaks from strings.
            $raw = json_decode($request->getContent(), true);
            $name = self::mask(is_array($raw) ? ($raw['name'] ?? null) : null);
        }

        return DB::transaction(function () use ($request, $found, $version, $target, $targetVersion, $action, $parts, $name, $suggestion): JsonResponse {
            $this->lockForWrite($request);
            Gate::authorize('editThemes', $this->currentWorkspace());
            $source = ThemeEdits::open($found->id, $version);
            $into = $target !== null ? ThemeEdits::open($target, $targetVersion) : null;
            if ($suggestion !== null) {
                self::checkSuggestion($suggestion, $source->id, $target, $action);
            }
            $destinations = [];
            if ($action === 'accept') {
                if ($source->status !== Theme::PROPOSED) {
                    ThemeEdits::refuse('not_proposed', 409);
                }
                $source->update(['status' => Theme::ACTIVE]);
            } elseif ($action === 'archive') {
                $source->update(['status' => Theme::ARCHIVED]);
                ThemeEdits::clearSuggestions([$source->id]);
            } elseif ($action === 'rename') {
                // A repeated name still consumes the version of the edit that supplied it.
                Theme::query()->whereKey($source->id)->increment('version', 1, ['name' => $name, 'named_by' => 'person', 'naming_failures' => 0]);
            } else {
                $destinations = ThemeEdits::move($source, $into, $parts, $action);
            }

            Audit::record('theme.'.$action, 'theme', $source->id, $this->user($request)->id);

            return response()->json(['data' => self::present(self::themes()->findOrFail($source->id)) + ['destinations' => $destinations]]);
        });
    }

    private static function checkSuggestion(int $id, int $source, ?int $target, string $action): void
    {
        $suggestion = ThemeSuggestion::query()->where('kind', $action)->find($id);
        if ($suggestion === null || ($action === 'merge'
            ? [$suggestion->theme_id, $suggestion->other_theme_id] !== [min($source, $target), max($source, $target)]
            : $suggestion->theme_id !== $source)) {
            throw new NotFoundHttpException;
        }
    }

    private static function id(mixed $value): int
    {
        if ((! is_int($value) && ! is_string($value)) || preg_match('/\A[1-9][0-9]{0,17}\z/', (string) $value) !== 1) {
            ThemeEdits::refuse('invalid_id');
        }

        return (int) $value;
    }

    /** @return list<list<int>> */
    private static function parts(mixed $groups): array
    {
        if (! is_array($groups) || ! array_is_list($groups) || $groups === [] || count($groups) > 5) {
            ThemeEdits::refuse('invalid_groups');
        }
        $parts = [];
        $seen = [];
        foreach ($groups as $group) {
            if (! is_array($group) || ! array_is_list($group) || $group === []) {
                ThemeEdits::refuse('invalid_groups');
            }
            $ids = array_map(self::id(...), $group);
            foreach ($ids as $id) {
                if (isset($seen[$id])) {
                    ThemeEdits::refuse('duplicate_segment');
                }
                $seen[$id] = true;
            }
            sort($ids);
            $parts[] = $ids;
        }
        usort($parts, fn ($a, $b) => $a[0] <=> $b[0]);

        return $parts;
    }

    private static function mask(#[\SensitiveParameter] mixed $name): string
    {
        if (! is_string($name) || ! ThemeName::valid($name)) {
            ThemeEdits::refuse('invalid_name');
        }
        try {
            $outcome = app(Masker::class)->mask($name, [], 'fa-rename-'.Str::random(24), 'theme', new MemorySubmissions, app(MaskingClock::class)->now() + 30);
        } catch (\Throwable) {
            ThemeEdits::refuse('masking_failed', 503);
        }
        if ($outcome->kind === MaskOutcome::MASKED && mb_strlen($outcome->maskedText, 'UTF-8') > 80) {
            ThemeEdits::refuse('invalid_name');
        }
        if ($outcome->kind !== MaskOutcome::MASKED || ! ThemeName::valid($outcome->maskedText)) {
            ThemeEdits::refuse('masking_failed', 503);
        }

        return BridgeCalls::trimEnd(BridgeCalls::trimStart($outcome->maskedText));
    }
}
