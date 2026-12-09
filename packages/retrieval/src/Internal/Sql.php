<?php

declare(strict_types=1);

namespace Citable\Retrieval\Internal;

use Illuminate\Database\Query\Expression;

/**
 * @internal
 */
final class Sql
{
    /**
     * A fragment for Laravel's builder, made only of names Identifier checked and quoted, fixed
     * text and placeholders; never of a value.
     *
     * @return Expression<literal-string>
     */
    public static function checked(string $sql): Expression
    {
        /** @var literal-string $sql */
        return new Expression($sql);
    }
}
