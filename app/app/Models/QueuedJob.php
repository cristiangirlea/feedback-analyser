<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A reservation on the queue, above a workspace. Only the queue writes these rows. */
final class QueuedJob extends Model
{
    protected $table = 'jobs';

    /** @param class-string $job */
    public static function attemptsFor(string $job, int $workspaceId): ?int
    {
        $attempts = self::query()
            ->whereRaw("payload::jsonb ->> 'displayName' = ?", [$job])
            ->whereRaw("payload::jsonb ->> 'workspaceId' = ?", [(string) $workspaceId])
            ->value('attempts');

        return $attempts === null ? null : (int) $attempts;
    }
}
