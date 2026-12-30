<?php

namespace App\Http\Controllers;

use App\Bridge\BridgeCalls;
use App\Masking\Masker;
use App\Masking\MaskingClock;
use App\Masking\MaskOutcome;
use App\Masking\MemorySubmissions;
use App\Models\MaskSpan;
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
use Illuminate\Database\Eloquent\Collection;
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
        $spans = [];
        /** @var Collection<int, MaskSpan> $masks */
        $masks = $segment->getRelation('spans');
        foreach ($masks as $mask) {
            $start = max($mask->masked_start, $segment->start_offset);
            $end = min($mask->masked_end, $segment->end_offset);
            if ($start < $end) {
                $spans[] = ['start' => $start - $segment->start_offset, 'end' => $end - $segment->start_offset, 'label' => $mask->label];
            }
        }

        return $segment->only(['id', 'comment_id', 'masked_text']) + ['spans' => $spans];
    }

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('view', $this->currentWorkspace());
        if ($request->query('board') === '1') {
            $pages = [];
            foreach ([...Theme::OPEN, Theme::ARCHIVED, Theme::MERGED] as $status) {
                $query = self::themes()->where('status', $status);
                $given = $request->query->has($status) ? ['cursor' => $request->query($status)] : [];
                $pages[$status] = $this->page($request, $query, 'id', self::present(...), counted: (clone $query)->select([]), given: $given)->getData(true);
            }

            return response()->json(['data' => $pages]);
        }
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
        $examples = Segment::query()->with('spans')->whereIn('id', ThemeExemplar::query()->where('theme_id', $found->id)->select('segment_id'))
            ->orderBy('id')->get()->map(self::segment(...));
        $suggestions = ThemeSuggestion::query()->where(fn ($q) => $q->where('theme_id', $found->id)->orWhere('other_theme_id', $found->id))
            ->whereIn('theme_id', Theme::query()->whereIn('status', Theme::OPEN)->select('id'))
            ->where(fn ($q) => $q->whereNull('other_theme_id')->orWhereIn('other_theme_id', Theme::query()->whereIn('status', Theme::OPEN)->select('id')))
            ->orderBy('id')->get(['id', 'kind', 'theme_id', 'other_theme_id']);

        $others = $suggestions->map(fn (ThemeSuggestion $item) => $item->theme_id === $found->id ? $item->other_theme_id : $item->theme_id)->filter();
        $destinations = self::themes()->whereIn('status', Theme::OPEN)->whereIntegerInRaw('id', $others->all())->get()->keyBy('id');
        $shown = [];
        foreach ($suggestions as $item) {
            if ($item->kind === 'split') {
                $shown[] = ['id' => $item->id, 'kind' => 'split'];

                continue;
            }
            $other = $destinations->get($item->theme_id === $found->id ? $item->other_theme_id : $item->theme_id);
            if ($other !== null) {
                $shown[] = ['id' => $item->id, 'kind' => 'merge', 'other' => $other->only(['id', 'name', 'member_count', 'status', 'version'])];
            }
        }

        return response()->json(['data' => self::present($found) + ['exemplars' => $examples, 'suggestions' => $shown]]);
    }

    public function segments(Request $request, string $workspace, string $theme): JsonResponse
    {
        $found = $this->find($theme);
        $query = Segment::query()->with('spans')->whereIn('id', ThemeAssignment::query()->where('theme_id', $found->id)->select('segment_id'));

        return $this->page($request, $query, 'id', self::segment(...), counted: clone $query);
    }

    public function preview(Request $request, string $workspace, string $theme): JsonResponse
    {
        $connection = (new Segment)->getConnection();

        return $connection->transaction(function () use ($connection, $request, $theme): JsonResponse {
            if ($connection->transactionLevel() === 1) {
                $connection->statement('set transaction isolation level repeatable read, read only');
            }

            return $this->offered($request, $this->find($theme));
        });
    }

    private function offered(Request $request, Theme $found): JsonResponse
    {
        $groups = $request->query('groups', '2');
        if (! is_string($groups) || ! in_array((string) $groups, ['2', '3', '4', '5'], true)) {
            ThemeEdits::refuse('invalid_groups');
        }
        ThemeEdits::open($found->id, $found->version);
        $members = Segment::query()->with('spans')->whereIn('id', ThemeAssignment::query()->where('theme_id', $found->id)->select('segment_id'));
        if ($request->query->has('suggestion_id')) {
            $id = self::id($request->query('suggestion_id'));
            $suggestion = ThemeSuggestion::query()->where('kind', 'split')->where('theme_id', $found->id)->find($id);
            if ($suggestion === null) {
                ThemeEdits::refuse('stale_theme', 409);
            }
            $parts = ThemeSplit::suggested($found->id, $suggestion->parts ?? []);
        } else {
            $parts = ThemeSplit::preview($found->id, (int) $groups);
        }

        $partCount = count($parts);
        $parts = array_slice($parts, 0, 5);
        $samples = array_merge(...array_map(fn (array $part) => array_slice($part, 0, 3), $parts));
        $rows = (clone $members)->whereIntegerInRaw('id', $samples)->get()->keyBy('id');
        $offered = [];
        foreach ($parts as $part) {
            $examples = [];
            foreach (array_slice($part, 0, 3) as $id) {
                $row = $rows->get($id);
                if ($row === null) {
                    ThemeEdits::refuse('stale_theme', 409);
                }
                $examples[] = self::segment($row);
            }
            $offered[] = ['ids' => $part, 'count' => count($part), 'examples' => $examples];
        }

        $data = ['version' => $found->version, 'part_count' => $partCount, 'groups' => $offered];
        if ($request->query->has('group')) {
            $index = self::id($request->query('group')) - 1;
            if (! isset($parts[$index])) {
                ThemeEdits::refuse('stale_theme', 409);
            }
            $query = $members->whereIntegerInRaw('id', $parts[$index]);
            $data['members'] = $this->page($request, $query, 'id', self::segment(...), counted: clone $query)->getData(true);
        }

        return response()->json(['data' => $data]);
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
