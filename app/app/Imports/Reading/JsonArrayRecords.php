<?php

namespace App\Imports\Reading;

use App\Enums\RowReason;
use App\Imports\UploadUnavailable;
use Generator;

/**
 * A JSON array of objects, read as a stream: the array is never decoded as a whole, only one
 * element at a time, and an element longer than the limit is read past. A record's number is
 * its place in the array, from 1, since a whole array can sit on one line. The array itself is
 * read strictly: an element left out, a comma missing between two, a comma before the closing
 * bracket, anything after it, or an end before it, makes the file one that cannot be read.
 */
final class JsonArrayRecords implements Records
{
    private const int CHUNK_BYTES = 65536;

    private const string SPACE = " \t\r\n";

    // Where the reader stands between elements.
    private const int BEFORE_ARRAY = 0;

    private const int FIRST_VALUE_OR_END = 1;

    private const int VALUE = 2;

    private const int IN_VALUE = 3;

    private const int AFTER_VALUE = 4;

    private const int AFTER_ARRAY = 5;

    /**
     * @param  resource  $stream
     * @param  int  $offset  where an earlier read stopped: at the comma or bracket after an element
     * @param  int  $ordinal  how many elements it had read by then
     */
    public function __construct(
        private $stream,
        private readonly JsonObjects $objects,
        private readonly int $maxBytes,
        private readonly int $offset = 0,
        private readonly int $ordinal = 0,
    ) {}

    public function records(): Generator
    {
        fseek($this->stream, $this->offset);

        $state = $this->offset > 0 ? self::AFTER_VALUE : self::BEFORE_ARRAY;
        $ordinal = $this->ordinal;
        $chunkStart = $this->offset;
        $inString = false;
        $escaped = false;
        $depth = 0;
        $element = '';
        $tooLong = false;

        $append = function (string $bytes) use (&$element, &$tooLong): void {
            if ($tooLong) {
                return;
            }

            if (strlen($element) + strlen($bytes) > $this->maxBytes) {
                $tooLong = true;
                $element = '';

                return;
            }

            $element .= $bytes;
        };

        while (($chunk = fread($this->stream, self::CHUNK_BYTES)) !== false && $chunk !== '') {
            $length = strlen($chunk);
            $at = $chunkStart === 0 && str_starts_with($chunk, "\xEF\xBB\xBF") ? 3 : 0;

            while ($at < $length) {
                if ($state !== self::IN_VALUE) {
                    $at += strspn($chunk, self::SPACE, $at);

                    if ($at >= $length) {
                        break;
                    }

                    $byte = $chunk[$at];
                    $state = match (true) {
                        $state === self::BEFORE_ARRAY && $byte === '[' => self::FIRST_VALUE_OR_END,
                        $state === self::FIRST_VALUE_OR_END && $byte === ']' => self::AFTER_ARRAY,
                        $state === self::AFTER_VALUE && $byte === ',' => self::VALUE,
                        $state === self::AFTER_VALUE && $byte === ']' => self::AFTER_ARRAY,
                        in_array($state, [self::FIRST_VALUE_OR_END, self::VALUE], true) && $byte !== ',' && $byte !== ']' => self::IN_VALUE,
                        default => throw new UploadUnavailable(UploadUnavailable::INVALID_JSON),
                    };

                    if ($state !== self::IN_VALUE) {
                        $at++;

                        continue;
                    }

                    $ordinal++;
                    $element = '';
                    $tooLong = false;
                    $depth = 0;
                }

                if ($escaped) {
                    $append($chunk[$at]);
                    $at++;
                    $escaped = false;

                    continue;
                }

                $ended = false;

                if ($inString) {
                    // Runs of ordinary bytes are taken whole; only the bytes that change the state are looked at.
                    $run = strcspn($chunk, '"\\', $at);
                    $append(substr($chunk, $at, $run));
                    $at += $run;

                    if ($at >= $length) {
                        break;
                    }

                    $escaped = $chunk[$at] === '\\';
                    $inString = $escaped;
                    $append($chunk[$at]);
                    $at++;
                    // A string that is the element itself ends the element.
                    $ended = ! $inString && $depth === 0;
                } else {
                    // Inside an object or a list a comma or a space is part of it; outside, it ends a bare value.
                    $run = strcspn($chunk, $depth === 0 ? '"{}[],'.self::SPACE : '"{}[]', $at);
                    $append(substr($chunk, $at, $run));
                    $at += $run;

                    if ($at >= $length) {
                        break;
                    }

                    $byte = $chunk[$at];

                    if ($byte === '"' || $byte === '{' || $byte === '[') {
                        $inString = $byte === '"';
                        $depth += $inString ? 0 : 1;
                        $append($byte);
                        $at++;
                    } elseif ($depth > 0) {
                        // The bracket that closes the element ends it: what follows is not part of it.
                        $depth--;
                        $append($byte);
                        $at++;
                        $ended = $depth === 0;
                    } else {
                        // A comma, a closing bracket or a space after a bare value: left for the next step.
                        $ended = true;
                    }
                }

                if ($ended) {
                    // Where the element stops is where a later run goes on: only a comma or the closing bracket may follow.
                    $state = self::AFTER_VALUE;

                    yield $this->record($ordinal, $element, $tooLong, $chunkStart + $at);

                    $element = '';
                }
            }

            $chunkStart += $length;
        }

        // The file ended before the array was closed.
        if ($state !== self::AFTER_ARRAY) {
            throw new UploadUnavailable(UploadUnavailable::INVALID_JSON);
        }
    }

    private function record(int $ordinal, string $element, bool $tooLong, int $offset): Record
    {
        if ($tooLong) {
            return Record::bad($ordinal, RowReason::LineTooLong, [$offset, $ordinal]);
        }

        $columns = $this->objects->columns(trim($element));

        return $columns instanceof RowReason
            ? Record::bad($ordinal, $columns, [$offset, $ordinal])
            : Record::of($ordinal, $columns, [$offset, $ordinal]);
    }
}
