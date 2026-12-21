<?php

namespace App\Demo;

use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use RuntimeException;

/**
 * The rows of the Bitext customer support file that the demo imports: its message, category and
 * intent, sampled with a fixed seed. The file is ordered by intent, so its first rows would
 * cover few intents. Nothing here keeps a value beyond the run, and no message names a value.
 */
final class BitextSample
{
    public const string TEXT = 'instruction';

    /** @var list<string> the columns the demo imports, in the order it writes them */
    public const array COLUMNS = [self::TEXT, 'category', 'intent'];

    // The size and SHA-256 of the pinned file, as eval/pins/datasets.json records them; only that file is seeded.
    public const int PINNED_BYTES = 19202474;

    public const string PINNED_SHA256 = '6f81102b0100b97b8468eb04368033a23206bf1fde9d53500d5806ec1001a434';

    // Fixed, so the same number of rows gives the same rows, and so the same file, on every run.
    private const int SEED = 20261209;

    /**
     * Every row of the file, in file order, as the three columns.
     *
     * @return list<list<string>>
     *
     * @throws RuntimeException when the file cannot be read or is not in the Bitext column layout
     */
    public static function read(string $path): array
    {
        $stream = is_file($path) && is_readable($path) ? fopen($path, 'rb') : false;

        if ($stream === false) {
            throw new RuntimeException('The file given with --file cannot be read.');
        }

        try {
            $header = self::record($stream);

            if ($header !== null && isset($header[0])) {
                $header[0] = (string) preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);
            }

            $places = [];

            foreach (self::COLUMNS as $column) {
                $place = $header === null ? false : array_search($column, $header, true);

                if ($place === false) {
                    throw new RuntimeException('The file is not in the Bitext column layout: its first row must name the columns '.implode(', ', self::COLUMNS).'.');
                }

                $places[] = $place;
            }

            $rows = [];
            $line = 1;

            while (($record = self::record($stream)) !== null) {
                $line++;

                // A blank line is no row.
                if ($record === [null]) {
                    continue;
                }

                if (count($record) !== count((array) $header)) {
                    throw new RuntimeException("The file is not in the Bitext column layout: record {$line} has another number of cells than the first row.");
                }

                $rows[] = array_map(fn (int $place): string => (string) $record[$place], $places);
            }

            if ($rows === []) {
                throw new RuntimeException('The file has no rows below its first row.');
            }

            return $rows;
        } finally {
            fclose($stream);
        }
    }

    /**
     * The given number of rows, chosen with the fixed seed, in the order of the file.
     *
     * @param  list<list<string>>  $rows
     * @return list<list<string>>
     */
    public static function sample(array $rows, int $count): array
    {
        if ($count < 1 || $count > count($rows)) {
            throw new RuntimeException('The sample must be at least one row and at most the rows of the file.');
        }

        $chosen = (new Randomizer(new Xoshiro256StarStar(self::SEED)))->pickArrayKeys($rows, $count);
        sort($chosen);

        return array_map(fn (int $index): array => $rows[$index], $chosen);
    }

    /**
     * The rows as a CSV file with a header row, quoted as the import reads it.
     *
     * @param  list<list<string>>  $rows
     */
    public static function write(array $rows, string $path): void
    {
        $stream = fopen($path, 'wb');

        if ($stream === false) {
            throw new RuntimeException('The temporary file cannot be written.');
        }

        try {
            foreach ([self::COLUMNS, ...$rows] as $row) {
                if (fputcsv($stream, $row, ',', '"', '', "\n") === false) {
                    throw new RuntimeException('The temporary file cannot be written.');
                }
            }
        } finally {
            fclose($stream);
        }
    }

    /**
     * One record of a CSV file, with RFC 4180 quoting and no escape character.
     *
     * @param  resource  $stream
     * @return list<string|null>|null
     */
    private static function record($stream): ?array
    {
        $record = fgetcsv($stream, null, ',', '"', '');

        return $record === false ? null : $record;
    }
}
