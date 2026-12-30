<?php

namespace App\Themes;

use App\Models\Segment;
use App\Models\Theme;
use App\Models\ThemeAssignment;
use App\Models\ThemeRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * The input of one `themes.group` request for the current workspace: the next segments that have
 * a vector of the workspace's model and no theme, the existing themes near them, the rules that
 * name them and the themes those rules hold them to. Only ids, vectors, statuses and, for a
 * grouping, the segments' masked text. Sized to stay within the protocol's body limit.
 */
final class ThemeRequest
{
    // The protocol takes 262144 bytes in one request body; this leaves room for its envelope.
    public const int BUDGET_BYTES = 240000;

    // The nearest themes of each segment that the request carries; the layer picks among them.
    public const int CANDIDATES = 4;

    // Pending segments read at once while a request is filled.
    private const int READ_AHEAD = 200;

    // A base64 vector of 384 32-bit floats, and the JSON around one entry.
    private const int VECTOR_BYTES = 2048;

    private const int ENTRY_BYTES = 64;

    private const int TEXT_CHARS = 8192;

    /**
     * @param  array<string, mixed>  $input  what is sent
     * @param  list<int>  $segmentIds  the segments sent to be placed
     * @param  string  $rulesSeen  a digest of every rule of the workspace when it was read
     * @param  string  $versions  versions of the candidates, ordered by id
     */
    private function __construct(public readonly array $input, public readonly array $segmentIds, public readonly string $rulesSeen, public readonly string $versions) {}

    /**
     * The next request, or null when no segment is waiting. `assign` takes the segments never
     * offered to the existing themes; `group` takes the unassigned ones left in this pass.
     */
    public static function next(string $mode, int $modelId, int $after = 0, int $upper = PHP_INT_MAX, ?int $passStart = null): ?self
    {
        return self::snapshot(fn () => self::readBatch($mode, $modelId, $after, $upper, $passStart));
    }

    /** @param  \Closure(): ?self  $read */
    private static function snapshot(\Closure $read): ?self
    {
        $connection = (new Segment)->getConnection();
        $outermost = $connection->transactionLevel() === 0;

        return $connection->transaction(function () use ($connection, $outermost, $read): ?self {
            if ($outermost) {
                $connection->statement('set transaction isolation level repeatable read, read only');
            }

            return $read();
        });
    }

    private static function readBatch(string $mode, int $modelId, int $after, int $upper, ?int $passStart): ?self
    {
        $query = self::pending($mode, $modelId, $after, $upper, $passStart);
        if ($mode === GroupingProcessor::GROUP) {
            // Keep nearby items together even when their ids span several requests.
            $seed = (clone $query)->first([DB::raw('embeddings.embedding::text as embedding')])?->getAttribute('embedding');
            if (is_string($seed)) {
                $query->reorder()->orderByRaw('embeddings.embedding <=> ?::vector', [$seed])->orderBy('segments.id');
            }
        }

        return self::build($mode, $modelId, $query->pluck('segments.id')->all());
    }

    /** @param list<int> $ids */
    public static function recheck(string $mode, int $modelId, array $ids, ?int $passStart): ?self
    {
        return self::snapshot(function () use ($mode, $modelId, $ids, $passStart): ?self {
            $available = self::pending($mode, $modelId, 0, PHP_INT_MAX, $passStart)->whereIn('segments.id', $ids)->pluck('segments.id')->all();

            return self::build($mode, $modelId, array_values(array_intersect($ids, $available)));
        });
    }

    /** @param list<int> $ids */
    private static function build(string $mode, int $modelId, array $ids): ?self
    {
        if ($ids === []) {
            return null;
        }
        $rows = self::withVectors($modelId)->whereIn('segments.id', $ids)
            ->get(['segments.id', 'segments.masked_text', DB::raw('embeddings.embedding::text as embedding')])->keyBy('id');
        $rules = ThemeRule::query()->orderBy('id')->get();
        $budget = self::BUDGET_BYTES - 512;
        $segments = [];
        $themeIds = [];
        $sent = [];

        foreach ($ids as $id) {
            $row = $rows->get($id);
            if ($row === null) {
                continue;
            }
            $vector = (string) $row->getAttribute('embedding');
            $text = $mode === GroupingProcessor::GROUP ? mb_substr($row->masked_text, 0, self::TEXT_CHARS, 'UTF-8') : null;
            $candidates = self::nearest($modelId, $vector);
            $added = array_values(array_diff($candidates, $themeIds));
            $cost = self::VECTOR_BYTES + self::ENTRY_BYTES + ($text === null ? 0 : strlen(json_encode($text, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '')) + count($added) * (self::VECTOR_BYTES + self::ENTRY_BYTES);

            if ($cost > $budget) {
                break;
            }

            $budget -= $cost;
            $themeIds = [...$themeIds, ...$added];
            $sent[] = (int) $row->id;
            $segments[] = ['id' => (string) $row->id, 'vector' => self::packed($vector)] + ($text === null ? [] : ['text' => $text]);
        }

        if ($segments === []) {
            return null;
        }

        // The rules that name a segment of this request, the assignments they hold other segments to, and their themes.
        $relevant = $rules->filter(fn (ThemeRule $rule): bool => array_intersect($rule->segmentIds(), $sent) !== [])->values();
        $named = array_values(array_diff(array_unique(array_merge([], ...$relevant->map(fn (ThemeRule $rule): array => $rule->segmentIds())->all())), $sent));
        $assignments = $named === [] ? [] : ThemeAssignment::query()->whereIn('segment_id', $named)->orderBy('segment_id')->get(['segment_id', 'theme_id'])->all();
        $themeIds = array_values(array_unique([
            ...$themeIds,
            ...array_map(fn (ThemeAssignment $assignment): int => $assignment->theme_id, $assignments),
            ...$relevant->pluck('theme_id')->filter()->map(fn (mixed $id): int => (int) $id)->all(),
        ]));
        sort($themeIds);

        $rows = Theme::query()->whereIn('id', $themeIds)->orderBy('id')
            ->get(['id', 'status', 'centre_model_id', DB::raw('centre::text as centre_text'), 'member_count', 'version']);
        $themes = $rows
            ->map(fn (Theme $theme): array => [
                'id' => (string) $theme->id,
                'member_count' => (int) $theme->getAttribute('member_count'),
                // A merged theme takes no items, as an archived one; the analyst knows the open states and archived.
                'status' => in_array($theme->status, [Theme::PROPOSED, Theme::ACTIVE], true) ? $theme->status : Theme::ARCHIVED,
                // A centre of another model's vectors has no direction among these.
                'centre' => $theme->centre_model_id === $modelId && is_string($theme->getAttribute('centre_text')) ? self::packed($theme->getAttribute('centre_text')) : null,
            ])->all();

        $input = [
            'mode' => $mode,
            'engine' => Config::string('themes.engine'),
            'bound' => Config::float('themes.bound'),
            'min_group_size' => Config::integer('themes.min_group_size'),
            'groups' => Config::integer('themes.groups'),
            'dimensions' => self::dimensions(),
            'segments' => $segments,
            'themes' => $themes,
            'assignments' => array_map(fn (ThemeAssignment $assignment): array => [(string) $assignment->segment_id, (string) $assignment->theme_id], $assignments),
            'rules' => $relevant->map(fn (ThemeRule $rule): array => self::rule($rule))->all(),
        ];

        return new self($input, $sent, self::digest($rules->all()), $rows->pluck('version')->implode(','));
    }

    /**
     * A digest of the workspace's rules, to see at the store whether one changed since the read.
     *
     * @param  list<ThemeRule>  $rules
     */
    public static function digest(array $rules): string
    {
        return hash('sha256', json_encode(array_map(fn (ThemeRule $rule): array => [$rule->id, $rule->kind, $rule->theme_id, $rule->groups], $rules), JSON_THROW_ON_ERROR));
    }

    // The width the embeddings column holds.
    public static function dimensions(): int
    {
        return 384;
    }

    /** @return Builder<Segment> */
    private static function withVectors(int $modelId): Builder
    {
        return self::unassigned()
            ->join('embeddings', function ($join) use ($modelId): void {
                $join->on('embeddings.segment_id', '=', 'segments.id')
                    ->on('embeddings.workspace_id', '=', 'segments.workspace_id')
                    ->where('embeddings.model_id', '=', $modelId);
            });
    }

    /** @return Builder<Segment> */
    public static function unassigned(): Builder
    {
        return Segment::query()->whereNotExists(ThemeAssignment::query()
            ->whereColumn('theme_assignments.workspace_id', 'segments.workspace_id')
            ->whereColumn('theme_assignments.segment_id', 'segments.id'));
    }

    /** @return Builder<Segment> */
    private static function pending(string $mode, int $modelId, int $after, int $upper, ?int $passStart): Builder
    {
        $query = self::withVectors($modelId)
            ->where('segments.id', '<=', $upper)
            ->where('segments.id', '>', $passStart === null ? $after : 0)
            ->orderBy('segments.id')
            ->limit(self::READ_AHEAD);

        if ($mode === GroupingProcessor::ASSIGN) {
            $query->whereRaw('segments.theme_checked_model_id is distinct from ?', [$modelId]);
        } elseif ($passStart !== null) {
            $query->whereRaw('segments.theme_group_pass_id is distinct from ?', [$passStart]);
        }

        return $query;
    }

    /**
     * The open themes nearest the vector, with centres of this model, in this workspace.
     *
     * @return list<int>
     */
    private static function nearest(int $modelId, string $vector): array
    {
        return Theme::query()
            ->whereIn('status', [Theme::PROPOSED, Theme::ACTIVE])
            ->where('centre_model_id', $modelId)
            ->whereNotNull('centre')
            ->orderByRaw('centre <=> ?::vector', [$vector])
            ->orderBy('id')
            ->limit(self::CANDIDATES)
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private static function rule(ThemeRule $rule): array
    {
        $id = ThemeRule::PREFIX.$rule->id;
        $ids = fn (array $group): array => array_map(fn (int $segment): string => (string) $segment, $group);

        return match ($rule->kind) {
            ThemeRule::CANNOT_LINK => ['id' => $id, 'kind' => $rule->kind, 'groups' => array_map($ids, $rule->groups)],
            ThemeRule::ITEMS_IN_THEME => ['id' => $id, 'kind' => $rule->kind, 'theme' => (string) $rule->theme_id, 'items' => $ids($rule->groups[0])],
            default => ['id' => $id, 'kind' => $rule->kind, 'items' => $ids($rule->groups[0])],
        };
    }

    // A vector as pgvector writes it, as base64 of little-endian 32-bit floats.
    private static function packed(string $vector): string
    {
        $values = array_map(floatval(...), explode(',', trim($vector, '[]')));

        return base64_encode(pack('g*', ...$values));
    }
}
