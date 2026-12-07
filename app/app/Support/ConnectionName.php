<?php

namespace App\Support;

/**
 * A connection can be asked for as `name::read`, `name::write` or `name::direct`. Every rule
 * about a connection is about the configured one behind such a name, so names are compared
 * without the suffix.
 */
final class ConnectionName
{
    public static function base(mixed $name): ?string
    {
        return is_string($name) && $name !== '' ? explode('::', $name, 2)[0] : null;
    }

    public static function is(mixed $name, string $base): bool
    {
        return self::base($name) === $base;
    }
}
