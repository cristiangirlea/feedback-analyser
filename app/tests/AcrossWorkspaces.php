<?php

namespace Tests;

use App\Support\WorkspaceContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * A bare query on a workspace table, for a test that wants to see every row. The tests run as
 * the application's role, which the database shows one workspace at a time, so the same query
 * runs once inside each workspace made since the test began and the answers are put together.
 * Which workspaces those are is read from the database, not remembered by the test.
 *
 * @mixin Builder
 */
final class AcrossWorkspaces
{
    public static bool $everyRowIsVisible = false;

    /** @var list<array{string, array<array-key, mixed>}> */
    private array $calls = [];

    public function __construct(private readonly string $table) {}

    /**
     * @param  array<array-key, mixed>  $arguments
     */
    public function __call(string $method, array $arguments): mixed
    {
        if (! in_array($method, ['count', 'exists', 'value', 'first', 'pluck', 'get', 'update', 'delete'], true)) {
            $this->calls[] = [$method, $arguments];

            return $this;
        }

        $ask = function () use ($method, $arguments): mixed {
            $query = DB::table($this->table);

            foreach ($this->calls as [$call, $with]) {
                $query->{$call}(...$with);
            }

            return $query->{$method}(...$arguments);
        };

        // Where a test has taken the policies away, one query already sees every workspace.
        if (self::$everyRowIsVisible) {
            return $ask();
        }

        $answers = [];

        foreach (TestCase::workspaceIds() as $workspaceId) {
            $answers[] = app(WorkspaceContext::class)->run($workspaceId, $ask);
        }

        return match ($method) {
            'count', 'update', 'delete' => array_sum($answers),
            'exists' => in_array(true, $answers, true),
            'value', 'first' => collect($answers)->first(fn (mixed $answer): bool => $answer !== null),
            'pluck' => self::together($answers, keyed: count($arguments) > 1),
            'get' => self::together($answers, keyed: false),
            default => throw new LogicException("Not put together: {$method}"),
        };
    }

    /**
     * @param  list<mixed>  $answers
     * @return Collection<array-key, mixed>
     */
    private static function together(array $answers, bool $keyed): Collection
    {
        return collect($answers)->reduce(
            fn (Collection $all, Collection $answer): Collection => $keyed ? $all->union($answer) : $all->concat($answer),
            collect(),
        );
    }
}
