<?php

namespace App\Support;

use Illuminate\Log\LogManager;
use RuntimeException;
use Throwable;

/** Settings the application refuses to start with, because they would expose detail or secrets. */
final class BootChecks
{
    /**
     * @param  array<array-key, mixed>  $channels
     */
    public static function run(string $environment, bool $debug, mixed $logChannel, array $channels, ?LogManager $logs = null): void
    {
        if ($environment === 'production' && $debug) {
            throw new RuntimeException('APP_DEBUG must be false when APP_ENV is production.');
        }

        // An unknown channel would fall back to a logger of last resort instead of the one chosen.
        self::requireChannel($logChannel, $channels);

        $members = is_string($logChannel) ? ($channels[$logChannel]['channels'] ?? []) : [];

        foreach (is_array($members) ? $members : [] as $member) {
            self::requireChannel($member, $channels);

            // A stack inside a stack could name the first one again and never finish resolving.
            if ($member === $logChannel || (($channels[$member]['driver'] ?? null) === 'stack')) {
                throw new RuntimeException("The log channel [{$logChannel}] must not stack itself or another stack; fix LOG_STACK.");
            }

            self::requireResolves($member, $logs);
        }

        self::requireResolves($logChannel, $logs);
    }

    /**
     * @param  array<array-key, mixed>  $channels
     */
    private static function requireChannel(mixed $name, array $channels): void
    {
        if (! is_string($name) || ! isset($channels[$name]) || $name === 'emergency') {
            $shown = is_string($name) ? $name : gettype($name);

            throw new RuntimeException("The log channel [{$shown}] is not configured; set LOG_CHANNEL and LOG_STACK to known channels.");
        }
    }

    // Builds the channel the way the framework would, but lets a failure (a bad level, say) stop the start.
    private static function requireResolves(string $name, ?LogManager $logs): void
    {
        if ($logs === null) {
            return;
        }

        try {
            (fn () => $this->resolve($name))->call($logs);
        } catch (Throwable $e) {
            throw new RuntimeException("The log channel [{$name}] cannot be built: {$e->getMessage()} Check LOG_LEVEL and the channel's settings.", 0, $e);
        }
    }
}
