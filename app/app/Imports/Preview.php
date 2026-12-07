<?php

namespace App\Imports;

use App\Models\Import;
use Illuminate\Support\Facades\Config;

/**
 * What a person needs to choose a mapping, and no value: the columns of the file, and for its
 * first records the kind of each cell and, for text, a rough length. A column whose first
 * values look like personal data or free text is marked, and cannot be a label or the external
 * id. It reads a bounded number of records, whether they can be used or not.
 */
final readonly class Preview
{
    // The length of a text cell is said as one of these, never as a number.
    private const array BUCKETS = [0 => 'empty', 10 => 'up_to_10', 100 => 'up_to_100', 1000 => 'up_to_1000'];

    public function __construct(private ImportFile $file) {}

    /**
     * @return array{format: string|null, has_header: bool, records_read: int, columns: list<array{name: string, personal: bool, free_text: bool}>, rows: list<array{line: int, cells: list<array{column: string, type: string, length: string|null}>}>}
     *
     * @throws UploadUnavailable
     */
    public function of(Import $import): array
    {
        $limit = Config::integer('imports.preview_rows');
        $maxColumns = Config::integer('imports.max_keys');
        /** @var array<string, array{filled: int, personal: int, free: int}> $columns */
        $columns = [];
        $rows = [];
        $read = 0;

        if ($import->format === Uploads::FORMAT_CSV) {
            foreach ($this->file->csvColumns($import) as $name) {
                $columns[$name] = ['filled' => 0, 'personal' => 0, 'free' => 0];
            }
        }

        foreach ($this->file->records($import) as $record) {
            $read++;

            if ($record->values !== null) {
                $cells = [];

                foreach ($record->values as $name => $value) {
                    $name = (string) $name;

                    if (! isset($columns[$name]) && count($columns) >= $maxColumns) {
                        continue;
                    }

                    $columns[$name] ??= ['filled' => 0, 'personal' => 0, 'free' => 0];
                    $value = trim($value);
                    $type = self::typeOf($value);
                    $cells[] = ['column' => $name, 'type' => $type, 'length' => $type === 'text' ? self::bucketOf($value) : null];

                    if ($value !== '') {
                        $columns[$name]['filled']++;
                        $columns[$name]['personal'] += Personal::looksPersonal($value) ? 1 : 0;
                        $columns[$name]['free'] += Personal::looksLikeFreeText($value) || mb_strlen($value) > Personal::MAX_LABEL_CHARS ? 1 : 0;
                    }
                }

                $rows[] = ['line' => $record->line, 'cells' => $cells];
            }

            // Every record counts, so a file of records that cannot be read is not read to its end.
            if ($read >= $limit) {
                break;
            }
        }

        $described = [];

        foreach ($columns as $name => $seen) {
            $described[] = [
                'name' => (string) $name,
                // One such value is enough: the column would be stored unmasked.
                'personal' => $seen['personal'] > 0,
                'free_text' => $seen['filled'] > 0 && $seen['filled'] < $seen['free'] * 2,
            ];
        }

        return ['format' => $import->format, 'has_header' => $import->has_header, 'records_read' => $read, 'columns' => $described, 'rows' => $rows];
    }

    // The kind of a value. A kind with few possible values says no more about it: no length at all.
    private static function typeOf(string $value): string
    {
        return match (true) {
            $value === '' => 'empty',
            in_array(strtolower($value), ['true', 'false'], true) => 'boolean',
            is_numeric($value) => 'number',
            preg_match('/^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}.*)?$/', $value) === 1 => 'date',
            default => 'text',
        };
    }

    private static function bucketOf(string $value): string
    {
        $length = mb_strlen($value);

        foreach (self::BUCKETS as $upTo => $bucket) {
            if ($length <= $upTo) {
                return $bucket;
            }
        }

        return 'longer';
    }
}
