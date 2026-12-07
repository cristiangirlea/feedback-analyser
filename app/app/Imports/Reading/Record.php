<?php

namespace App\Imports\Reading;

use App\Enums\RowReason;

/**
 * One record of a file: where it starts, and either its values by column name or why it could
 * not be read. It also says where the file goes on after it. Held in memory only, for as long
 * as its row is being judged.
 */
final readonly class Record
{
    /**
     * @param  array<string, string>|null  $values
     * @param  array{int, int}  $next  the byte offset to go on from after this record, and the lines or records read by then
     */
    private function __construct(public int $line, public ?array $values, public ?RowReason $problem, public array $next) {}

    /**
     * @param  array<string, string>  $values
     * @param  array{int, int}  $next
     */
    public static function of(int $line, array $values, array $next = [0, 0]): self
    {
        return new self($line, $values, null, $next);
    }

    /**
     * @param  array{int, int}  $next
     */
    public static function bad(int $line, RowReason $problem, array $next = [0, 0]): self
    {
        return new self($line, null, $problem, $next);
    }

    // A dump of a record shows where it was, never what it held.
    /**
     * @return array<string, int|string|null>
     */
    public function __debugInfo(): array
    {
        return ['line' => $this->line, 'problem' => $this->problem?->value];
    }
}
