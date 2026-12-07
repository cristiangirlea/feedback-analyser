<?php

namespace App\Imports;

use App\Enums\RowReason;

/**
 * The mapped fields of one line, in memory only: the unmasked text of a comment. It goes to
 * the dedup key and to the masking job and nowhere else. It cannot be serialised, and a dump
 * of it shows the line number alone.
 */
final readonly class MappedRow
{
    /**
     * @param  array<string, string>  $labels  by column name
     * @param  array{int, int}  $next  where the file goes on after this row: a byte offset, and the lines or records read by then
     */
    public function __construct(
        public int $line,
        public ?RowReason $problem,
        public string $text = '',
        public ?string $externalId = null,
        // UTC, as `2026-01-31T12:00:00Z`.
        public ?string $date = null,
        public ?int $rating = null,
        public ?string $language = null,
        public array $labels = [],
        public array $next = [0, 0],
    ) {}

    public function isGood(): bool
    {
        return $this->problem === null;
    }

    /**
     * @return array<string, int|string|null>
     */
    public function __debugInfo(): array
    {
        return ['line' => $this->line, 'problem' => $this->problem?->value];
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new \LogicException('The fields of a row are never serialised: they would carry unmasked text into a queue or a cache.');
    }
}
