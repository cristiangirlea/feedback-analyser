<?php

namespace App\Embedding;

use App\Masking\LeaseLost;
use App\Models\Workspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;

/**
 * Which embedding run may work in a workspace, and until when the stage waits there: the masking
 * stage's lease and pause, kept on the workspace row. A run takes the lease for its whole length;
 * every write of a run checks, under the workspace's lock, that it still holds a lease that has
 * not run out. The rebuild takes the lease past a pause, never past another run's lease.
 */
class EmbeddingLease
{
    protected const string PREFIX = 'embed';

    protected const string CONFIG = 'embedding';

    // Seconds a lease outlasts the worker's timeout for a run.
    public const int MARGIN_SECONDS = 5;

    // The lease's token when this run took it, or null when another run holds it or a pause is in force.
    public function take(int $workspaceId, bool $pastPause = false): ?string
    {
        $token = (string) Str::uuid();
        $now = now()->utc();
        $query = self::unleased(Workspace::query()->whereKey($workspaceId));

        if (! $pastPause) {
            $query = self::unpaused($query);
        }

        // One statement: of two runs that try at once, the database lets one through.
        $taken = Workspace::withoutTimestamps(fn (): int => $query->update([
            static::PREFIX.'_lease' => $token,
            static::PREFIX.'_lease_until' => $now->copy()->addSeconds(Config::integer(static::CONFIG.'.job_timeout') + static::MARGIN_SECONDS),
        ]));

        return $taken === 1 ? $token : null;
    }

    public function release(int $workspaceId, string $token): void
    {
        Workspace::withoutTimestamps(fn (): int => Workspace::query()->whereKey($workspaceId)->where(static::PREFIX.'_lease', $token)->update([static::PREFIX.'_lease' => null, static::PREFIX.'_lease_until' => null]));
    }

    /**
     * On the workspace the run has locked: a pause from now, or none, for a run that still holds the lease.
     *
     * @throws LeaseLost
     */
    public function pause(Workspace $locked, string $token, ?int $seconds): void
    {
        static::hold($locked, $token);
        Workspace::withoutTimestamps(fn (): int => Workspace::query()->whereKey($locked->id)->update([static::PREFIX.'_paused_until' => $seconds === null ? null : now()->utc()->addSeconds(max(1, $seconds))]));
    }

    /**
     * For a write of a run, on the workspace it has locked: the run must still hold a lease that has not run out.
     *
     * @throws LeaseLost
     */
    public static function hold(Workspace $locked, string $token): void
    {
        $until = $locked->{static::PREFIX.'_lease_until'};

        if ($locked->{static::PREFIX.'_lease'} !== $token || ! is_string($until) || Carbon::parse($until, 'UTC')->lte(now()->utc())) {
            throw new LeaseLost;
        }
    }

    // Seconds until a run may take the lease: the later of the pause's end and the lease's; 0 when it may now.
    public function waitFor(int $workspaceId): int
    {
        $workspace = Workspace::query()->whereKey($workspaceId)->first(['id', static::PREFIX.'_paused_until', static::PREFIX.'_lease_until']);
        $wait = 0;

        foreach ([$workspace?->{static::PREFIX.'_paused_until'}, $workspace?->{static::PREFIX.'_lease_until'}] as $until) {
            if (is_string($until)) {
                $wait = max($wait, (int) ceil(now()->utc()->diffInSeconds(Carbon::parse($until, 'UTC'), false)));
            }
        }

        return $wait;
    }

    /**
     * @param  Builder<Workspace>  $workspaces
     * @return Builder<Workspace>
     */
    public static function free(Builder $workspaces): Builder
    {
        return self::unpaused(self::unleased($workspaces));
    }

    /**
     * @param  Builder<Workspace>  $workspaces
     * @return Builder<Workspace>
     */
    private static function unleased(Builder $workspaces): Builder
    {
        return $workspaces->where(fn (Builder $query) => $query->whereNull(static::PREFIX.'_lease_until')->orWhere(static::PREFIX.'_lease_until', '<=', now()->utc()));
    }

    /**
     * @param  Builder<Workspace>  $workspaces
     * @return Builder<Workspace>
     */
    private static function unpaused(Builder $workspaces): Builder
    {
        return $workspaces->where(fn (Builder $query) => $query->whereNull(static::PREFIX.'_paused_until')->orWhere(static::PREFIX.'_paused_until', '<=', now()->utc()));
    }
}
