<?php

namespace App\Support;

use Illuminate\Encryption\Encrypter;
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

    // The limiter's stored keys and the framework's encryption are only as secret as this key.
    public static function requireApplicationKey(mixed $key, string $cipher): void
    {
        if (! self::applicationKeyIsValid($key, $cipher)) {
            throw new RuntimeException('APP_KEY is empty or not a valid key; `php artisan key:generate --show` prints one.');
        }
    }

    public static function applicationKeyIsValid(mixed $key, string $cipher): bool
    {
        if (! is_string($key) || $key === '') {
            return false;
        }

        $raw = str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7), true) : $key;

        return is_string($raw) && Encrypter::supported($raw, $cipher);
    }

    /**
     * Nothing that serves may be pointed at the connection of the role that owns the tables:
     * not the default connection (where the rate limits count), and not the cache, the session
     * or the queue.
     *
     * @param  array<string, mixed>  $settings  the configuration groups to look through, by name
     */
    public static function keepMigrationConnectionApart(array $settings): void
    {
        foreach ($settings as $group => $value) {
            $found = self::pointsAtMigrationConnection($group, $value);

            if ($found !== null) {
                throw new RuntimeException("The setting [{$found}] names the database connection [".MigrationConnection::NAME.'], which is for the migrations only.');
            }
        }
    }

    // The path of the first setting under the value that names a database connection as the migration one.
    private static function pointsAtMigrationConnection(string $path, mixed $value): ?string
    {
        if (! is_array($value)) {
            return null;
        }

        foreach ($value as $key => $inner) {
            $names = in_array($key, ['default_connection', 'connection', 'lock_connection', 'database'], true);

            // With or without a suffix such as `::read`.
            if ($names && ConnectionName::is($inner, MigrationConnection::NAME)) {
                return "{$path}.{$key}";
            }

            $found = self::pointsAtMigrationConnection("{$path}.{$key}", $inner);

            if ($found !== null) {
                return $found;
            }
        }

        return null;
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
