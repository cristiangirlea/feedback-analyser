<?php

namespace App\Imports\Reading;

use App\Enums\RowReason;
use App\Imports\UploadUnavailable;
use Generator;

/**
 * CSV. The first row names the columns, or, when the upload said it does not, the columns are
 * named by position and the first row is a row like any other. Quoted fields may hold the
 * delimiter, doubled quotes and newlines; a record that spans lines is numbered by the line it
 * starts on. Every cell is plain text: nothing here evaluates or rewrites a value.
 */
final class CsvRecords implements Records
{
    private const array DELIMITERS = [',', ';', "\t", '|'];

    // How many records are looked at to find the delimiter.
    private const int SAMPLE_RECORDS = 10;

    private readonly LineReader $lines;

    /** @var list<string> */
    private array $columns = [];

    private ?string $problem = null;

    private bool $prepared = false;

    private string $delimiter = ',';

    /**
     * @param  resource  $stream
     */
    public function __construct(
        $stream,
        private readonly int $maxBytes,
        private readonly int $maxColumns,
        private readonly bool $hasHeader = true,
        private readonly int $offset = 0,
        private readonly int $line = 0,
    ) {
        $this->lines = new LineReader($stream, $maxBytes);
    }

    /**
     * The column names: the first row's cells, or `column_1`, `column_2` and so on.
     *
     * @return list<string>
     *
     * @throws UploadUnavailable when the first row cannot give the file its columns
     */
    public function columns(): array
    {
        $this->prepare();

        if ($this->problem !== null) {
            throw new UploadUnavailable($this->problem);
        }

        return $this->columns;
    }

    public function records(): Generator
    {
        $columns = $this->columns();

        while (($next = $this->nextRecord()) !== null) {
            [$line, $record] = $next;
            $position = [$this->lines->offset(), $this->lines->line()];

            if ($record instanceof RowReason) {
                yield Record::bad($line, $record, $position);

                continue;
            }

            $cells = str_getcsv($record, $this->delimiter, '"', '');

            if (count($cells) !== count($columns)) {
                yield Record::bad($line, RowReason::MalformedRow, $position);

                continue;
            }

            yield Record::of($line, array_combine($columns, array_map(strval(...), $cells)), $position);
        }
    }

    // Reads the first record for the delimiter and the columns, then stands where the reading is to go on.
    private function prepare(): void
    {
        if ($this->prepared) {
            return;
        }

        $this->prepared = true;
        // The first records as text, to see how they split. One that cannot be read says nothing, unless it is the first.
        $sample = [];

        while (count($sample) < self::SAMPLE_RECORDS && ($next = $this->nextRecord()) !== null) {
            if (is_string($next[1])) {
                $sample[] = $next[1];
            } elseif ($sample === []) {
                break;
            }
        }

        if ($sample === []) {
            $this->problem = UploadUnavailable::NO_COLUMNS;

            return;
        }

        $delimiter = self::delimiterOf($sample);

        if ($delimiter === null) {
            $this->problem = UploadUnavailable::DELIMITER_UNCLEAR;

            return;
        }

        $this->delimiter = $delimiter;
        $cells = array_map(trim(...), array_map(strval(...), str_getcsv($sample[0], $this->delimiter, '"', '')));

        if (count($cells) > $this->maxColumns) {
            $this->problem = UploadUnavailable::TOO_MANY_COLUMNS;

            return;
        }

        // Back to the start: the records looked at are read again as what they are.
        $this->lines->seek(0, 0);

        if ($this->hasHeader) {
            $this->problem = match (true) {
                in_array('', $cells, true), count(array_unique($cells)) !== count($cells) => UploadUnavailable::NO_COLUMNS,
                ! array_all($cells, Text::isName(...)) => UploadUnavailable::NAME_INVALID,
                default => null,
            };
            $this->columns = $cells;
            // The first row is the names, and is read past.
            $this->nextRecord();
        } else {
            // Nothing of the first row becomes a name; it is the first row.
            $this->columns = array_map(fn (int $place): string => "column_{$place}", range(1, count($cells)));
        }

        if ($this->offset > 0) {
            $this->lines->seek($this->offset, $this->line);
        }
    }

    /**
     * The next whole record as text with the line it starts on, or the reason it could not be read.
     *
     * @return array{int, string|RowReason}|null
     */
    private function nextRecord(): ?array
    {
        $start = 0;
        $record = null;
        $quotes = 0;
        $tooLong = false;

        while (($next = $this->lines->next()) !== null) {
            [$line, $text, $quotesOfLongLine] = $next;

            if ($record === null) {
                if ($text !== null && trim($text) === '') {
                    continue;
                }

                $start = $line;
                $record = '';
                $joined = (string) $text;
            } else {
                $joined = $record."\n".$text;
            }

            if ($text === null || $tooLong || strlen($joined) > $this->maxBytes) {
                // Read past, to the end of its quoted field, without being kept: its quotes are still counted.
                $tooLong = true;
                $record = '';
            } else {
                $record = $joined;
            }

            $quotes += $text === null ? $quotesOfLongLine : substr_count($text, '"');

            // An odd number of quotes means a quoted field is still open.
            if ($quotes % 2 === 1) {
                continue;
            }

            if ($tooLong) {
                return [$start, RowReason::LineTooLong];
            }

            return [$start, Text::isValid($record) ? $record : RowReason::InvalidEncoding];
        }

        // The file ended inside a quoted field.
        return $record === null ? null : [$start, RowReason::MalformedRow];
    }

    /**
     * The delimiter the first records agree on. A candidate must split the first record into
     * more than one cell; the one that splits the most records into that same number wins, and
     * between two that do equally well, the one that gives more cells. A file of one column has
     * no delimiter to find and is read with a comma. Null when two candidates cannot be told
     * apart: the first comment of a file may hold a comma, and must not decide alone.
     *
     * @param  non-empty-list<string>  $sample
     */
    private static function delimiterOf(array $sample): ?string
    {
        $fits = [];

        foreach (self::DELIMITERS as $candidate) {
            $cells = array_map(fn (string $record): int => count(str_getcsv($record, $candidate, '"', '')), $sample);

            if ($cells[0] > 1) {
                $fits[] = [count(array_keys($cells, $cells[0], true)), $cells[0], $candidate];
            }
        }

        if ($fits === []) {
            return ',';
        }

        rsort($fits);

        if (isset($fits[1]) && [$fits[1][0], $fits[1][1]] === [$fits[0][0], $fits[0][1]]) {
            return null;
        }

        return $fits[0][2];
    }
}
