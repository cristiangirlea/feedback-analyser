<?php

declare(strict_types=1);

namespace Citable\Retrieval;

/**
 * One searchable set of rows, described by the host. Every name is used as given, never guessed.
 */
interface Corpus
{
    /** The name stored with every search of this corpus. */
    public function name(): string;

    /** The table, optionally schema-qualified. */
    public function table(): string;

    /** The column whose value identifies a row; it must be unique in the table. */
    public function keyColumn(): string;

    /** The column excerpts are cut from. */
    public function textColumn(): string;

    /** The tsvector column, which the host keeps up to date. */
    public function searchVectorColumn(): string;

    /**
     * The columns that feed the search vector with a weight label each, or an empty array when
     * only the text column feeds it.
     *
     * @return array<string, string> column name to weight label (A, B, C or D)
     */
    public function weightedFields(): array;

    /**
     * The columns every scope must put an equality constraint on, at least one. The first one is
     * stored with each search record as the column a host writes row policies against.
     *
     * @return list<string>
     */
    public function requiredScopeColumns(): array;

    /**
     * Further columns a scope may put an equality constraint on.
     *
     * @return list<string>
     */
    public function optionalScopeColumns(): array;

    /**
     * The columns a scope may put optional filters on.
     *
     * @return list<string>
     */
    public function filterColumns(): array;

    /**
     * The filter columns that may be compared with a float; the others take strings, integers
     * and booleans only.
     *
     * @return list<string>
     */
    public function floatFilterColumns(): array;
}
