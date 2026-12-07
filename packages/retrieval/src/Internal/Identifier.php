<?php

declare(strict_types=1);

namespace Citable\Retrieval\Internal;

use Citable\Retrieval\Exceptions\InvalidIdentifier;

/**
 * @internal
 */
final class Identifier
{
    /** Returns the name double-quoted, after checking it is a plain identifier PostgreSQL will not truncate. */
    public static function quote(string $name): string
    {
        if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]{0,62}\z/', $name) !== 1) {
            throw new InvalidIdentifier('Not a plain SQL identifier: '.self::printable($name));
        }

        return '"'.$name.'"';
    }

    /** A table name may carry one schema in front. */
    public static function quoteTable(string $name): string
    {
        $parts = explode('.', $name);
        if (count($parts) > 2) {
            throw new InvalidIdentifier('Not a table name: '.self::printable($name));
        }

        return implode('.', array_map(self::quote(...), $parts));
    }

    // Keeps a hostile name from flooding or breaking a log line.
    private static function printable(string $name): string
    {
        return json_encode(mb_strcut($name, 0, 80), JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }
}
