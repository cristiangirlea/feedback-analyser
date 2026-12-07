<?php

namespace App\Imports;

use App\Imports\Reading\CsvRecords;
use App\Imports\Reading\JsonArrayRecords;
use App\Imports\Reading\JsonLineRecords;
use App\Imports\Reading\JsonObjects;
use App\Imports\Reading\Record;
use App\Imports\Reading\Records;
use App\Models\Import;
use Generator;
use Illuminate\Support\Facades\Config;

/**
 * The uploaded file of an import, read as a stream. This is the one place that turns a line
 * number back into the fields of its row: the import job reads every row here, and the masking
 * stage asks here for the rows it is about to mask. What it returns is unmasked text and stays
 * in memory.
 */
final readonly class ImportFile
{
    public function __construct(private Uploads $uploads) {}

    /**
     * The mapped fields of the given lines, by line number, read from the upload after its
     * fingerprint was checked. One pass over the file whatever the number of lines, so ask for
     * a batch. A line that is not in the file, or is a bad row, is left out.
     *
     * @param  list<int>  $lines
     * @return array<int, MappedRow>
     *
     * @throws UploadUnavailable when the upload is gone, was changed, or the import has no mapping
     */
    public function rows(Import $import, array $lines): array
    {
        $wanted = array_fill_keys($lines, true);
        $last = $lines === [] ? 0 : max($lines);
        $found = [];

        foreach ($this->mapped($import) as $row) {
            if (isset($wanted[$row->line]) && $row->isGood()) {
                $found[$row->line] = $row;
            }

            if ($row->line >= $last) {
                break;
            }
        }

        return $found;
    }

    /**
     * Every row of the file in order, good or bad, with only its mapped columns, from the start
     * or from the place an earlier row gave as its `next`.
     *
     * @param  array{int, int}  $from
     * @return Generator<int, MappedRow>
     *
     * @throws UploadUnavailable
     */
    public function mapped(Import $import, array $from = [0, 0]): Generator
    {
        $mapping = ColumnMapping::saved($import->column_mapping);

        if ($mapping === null) {
            throw new UploadUnavailable(UploadUnavailable::NO_MAPPING);
        }

        $mapper = new RowMapper($mapping, Config::integer('imports.max_text_chars'));

        foreach ($this->records($import, $from) as $record) {
            yield $mapper->map($record);
        }
    }

    /**
     * @param  array{int, int}  $from
     * @return Generator<int, Record>
     *
     * @throws UploadUnavailable
     */
    public function records(Import $import, array $from = [0, 0]): Generator
    {
        $stream = $this->uploads->open($import);

        if ($stream === null) {
            throw new UploadUnavailable(UploadUnavailable::NO_UPLOAD);
        }

        try {
            yield from self::reader($stream, (string) $import->format, $import->has_header, $from)->records();
        } finally {
            fclose($stream);
        }
    }

    /**
     * The column names of the CSV upload of an import.
     *
     * @return list<string>
     *
     * @throws UploadUnavailable
     */
    public function csvColumns(Import $import): array
    {
        $stream = $this->uploads->open($import);

        if ($stream === null) {
            throw new UploadUnavailable(UploadUnavailable::NO_UPLOAD);
        }

        try {
            $reader = self::reader($stream, Uploads::FORMAT_CSV, $import->has_header, [0, 0]);

            return $reader instanceof CsvRecords ? $reader->columns() : [];
        } finally {
            fclose($stream);
        }
    }

    /**
     * Looks at a file that was just sent, before it is kept: its columns and its first records.
     * Null when it can be read, or the code of what is wrong with it.
     */
    public static function refusalOf(string $path, string $format, bool $hasHeader): ?string
    {
        $stream = fopen($path, 'rb');

        if ($stream === false) {
            return UploadUnavailable::NO_UPLOAD;
        }

        try {
            $read = 0;

            foreach (self::reader($stream, $format, $hasHeader, [0, 0])->records() as $record) {
                if (++$read >= Config::integer('imports.preview_rows')) {
                    break;
                }
            }

            return null;
        } catch (UploadUnavailable $e) {
            return $e->reason;
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param  resource  $stream
     * @param  array{int, int}  $from
     */
    private static function reader($stream, string $format, bool $hasHeader, array $from): Records
    {
        $maxBytes = Config::integer('imports.max_line_bytes');
        $maxKeys = Config::integer('imports.max_keys');
        $objects = new JsonObjects(Config::integer('imports.json_max_depth'), $maxKeys);

        return match ($format) {
            Uploads::FORMAT_JSON => new JsonArrayRecords($stream, $objects, $maxBytes, ...$from),
            Uploads::FORMAT_JSON_LINES => new JsonLineRecords($stream, $objects, $maxBytes, ...$from),
            default => new CsvRecords($stream, $maxBytes, $maxKeys, $hasHeader, ...$from),
        };
    }
}
