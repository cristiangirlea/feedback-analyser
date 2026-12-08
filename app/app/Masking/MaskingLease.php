<?php

namespace App\Masking;

use App\Enums\ImportStatus;
use App\Models\Import;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;

/**
 * Which masking run may work on an import, and until when an import waits. A run takes the
 * import's lease for its whole length, so a second run, queued by the resume or left over from
 * an expired unique lock, never touches its rows at the same time. The lease ends a few seconds
 * after the worker would end the run, so a run the worker killed holds the next back only that
 * long. A pause is kept on the import, so a run queued before it began waits it out too. Neither
 * write moves the import's timestamp, which the stall rule reads. Every write of a run checks,
 * under the import's lock, that the run still holds a lease that has not run out, so a run that
 * outlived it writes nothing.
 */
final class MaskingLease
{
    // Seconds a lease outlasts the worker's timeout for a run.
    public const int MARGIN_SECONDS = 5;

    // The lease's token when this run took it, or null when another run holds it or a pause is in force.
    public function take(int $importId): ?string
    {
        $token = (string) Str::uuid();
        $now = now()->utc();

        // One statement: of two runs that try at once, the database lets one through.
        $taken = Import::withoutTimestamps(fn (): int => self::free(self::parsed($importId))->update([
            'mask_lease' => $token,
            'mask_lease_until' => $now->copy()->addSeconds(Config::integer('masking.job_timeout') + self::MARGIN_SECONDS),
        ]));

        return $taken === 1 ? $token : null;
    }

    public function release(int $importId, string $token): void
    {
        Import::withoutTimestamps(fn (): int => Import::query()->whereKey($importId)->where('mask_lease', $token)->update(['mask_lease' => null, 'mask_lease_until' => null]));
    }

    /**
     * On the import the run has locked: a pause from now, for a run that still holds the lease.
     *
     * @throws LeaseLost
     */
    public function pause(Import $locked, string $token, int $seconds): void
    {
        self::hold($locked, $token);
        Import::withoutTimestamps(fn (): int => Import::query()->whereKey($locked->id)->update(['mask_paused_until' => now()->utc()->addSeconds(max(1, $seconds))]));
    }

    /**
     * For a write of a run, on the import it has locked: the run must still hold the lease, and
     * the lease must not have run out, since from then another run may take it. Under that lock
     * no other run can take it before the write commits.
     *
     * @throws LeaseLost
     */
    public static function hold(Import $locked, string $token): void
    {
        $until = $locked->mask_lease_until;

        if ($locked->mask_lease !== $token || ! is_string($until) || Carbon::parse($until, 'UTC')->lte(now()->utc())) {
            throw new LeaseLost;
        }
    }

    // Seconds until a run may take the lease: the later of the pause's end and the lease's; 0 when it may now.
    public function waitFor(int $importId): int
    {
        $import = Import::query()->whereKey($importId)->first(['id', 'mask_paused_until', 'mask_lease_until']);
        $wait = 0;

        foreach ([$import?->mask_paused_until, $import?->mask_lease_until] as $until) {
            if (is_string($until)) {
                $wait = max($wait, (int) ceil(now()->utc()->diffInSeconds(Carbon::parse($until, 'UTC'), false)));
            }
        }

        return $wait;
    }

    /**
     * The imports with no live lease and no pause in force.
     *
     * @param  Builder<Import>  $imports
     * @return Builder<Import>
     */
    public static function free(Builder $imports): Builder
    {
        $now = now()->utc();

        return $imports
            ->where(fn (Builder $query) => $query->whereNull('mask_lease_until')->orWhere('mask_lease_until', '<=', $now))
            ->where(fn (Builder $query) => $query->whereNull('mask_paused_until')->orWhere('mask_paused_until', '<=', $now));
    }

    /**
     * @return Builder<Import>
     */
    private static function parsed(int $importId): Builder
    {
        return Import::query()->whereKey($importId)->where('status', ImportStatus::Parsed);
    }
}
