<?php

namespace App\Imports\Reading;

use App\Enums\RowReason;
use App\Imports\UploadUnavailable;
use stdClass;

/**
 * One JSON object as columns: every scalar becomes a column named by its key path (`a.b`).
 * Lists and nulls are left out. Depth and the number of keys are bounded, and a key path is a
 * column name like a CSV header: one that cannot be a name refuses the file.
 */
final readonly class JsonObjects
{
    public function __construct(private int $maxDepth, private int $maxKeys) {}

    /**
     * @return array<string, string>|RowReason
     *
     * @throws UploadUnavailable when a key path cannot be a column name
     */
    public function columns(string $json): array|RowReason
    {
        if (! Text::isValid($json)) {
            return RowReason::InvalidEncoding;
        }

        // Objects stay objects, so an empty object is not mistaken for a list.
        // The decoder counts a value inside the innermost object as one more level.
        $decoded = json_decode($json, false, max(1, $this->maxDepth) + 1, JSON_BIGINT_AS_STRING);

        if (! $decoded instanceof stdClass) {
            return RowReason::MalformedRow;
        }

        $columns = [];
        $keys = 0;

        return $this->flatten($decoded, '', $columns, $keys) ?? $columns;
    }

    /**
     * @param  array<string, string>  $columns
     * @param  array<string, true>  $taken  every path seen, also one of an object, a list or a null
     */
    private function flatten(stdClass $object, string $prefix, array &$columns, int &$keys, array &$taken = []): ?RowReason
    {
        foreach (get_object_vars($object) as $key => $value) {
            if (++$keys > $this->maxKeys) {
                return RowReason::MalformedRow;
            }

            $name = $prefix.$key;

            if (! Text::isName($name)) {
                throw new UploadUnavailable(UploadUnavailable::NAME_INVALID);
            }

            // `{"a.b": 1, "a": {"b": 2}}`: two values for one column, and no saying which is meant.
            if (isset($taken[$name])) {
                return RowReason::DuplicateColumn;
            }

            $taken[$name] = true;

            if ($value instanceof stdClass) {
                $problem = $this->flatten($value, $name.'.', $columns, $keys, $taken);

                if ($problem !== null) {
                    return $problem;
                }

                continue;
            }

            if (is_array($value)) {
                // A list is no column, but what it holds still counts against the bound.
                $keys += count($value, COUNT_RECURSIVE);

                if ($keys > $this->maxKeys) {
                    return RowReason::MalformedRow;
                }

                continue;
            }

            if ($value === null) {
                continue;
            }

            $columns[$name] = match (true) {
                is_bool($value) => $value ? 'true' : 'false',
                is_float($value) => (string) json_encode($value),
                default => (string) $value,
            };
        }

        return null;
    }
}
