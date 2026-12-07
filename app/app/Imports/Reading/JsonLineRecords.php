<?php

namespace App\Imports\Reading;

use App\Enums\RowReason;
use Generator;

/** One JSON object per line. Blank lines are skipped. */
final readonly class JsonLineRecords implements Records
{
    private LineReader $lines;

    /**
     * @param  resource  $stream
     */
    public function __construct($stream, private JsonObjects $objects, int $maxBytes, int $offset = 0, int $line = 0)
    {
        $this->lines = new LineReader($stream, $maxBytes);

        if ($offset > 0) {
            $this->lines->seek($offset, $line);
        }
    }

    public function records(): Generator
    {
        while (($next = $this->lines->next()) !== null) {
            [$line, $text] = $next;
            $position = [$this->lines->offset(), $this->lines->line()];

            if ($text === null) {
                yield Record::bad($line, RowReason::LineTooLong, $position);

                continue;
            }

            if (trim($text) === '') {
                continue;
            }

            $columns = $this->objects->columns($text);

            yield $columns instanceof RowReason ? Record::bad($line, $columns, $position) : Record::of($line, $columns, $position);
        }
    }
}
