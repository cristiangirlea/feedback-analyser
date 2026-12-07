<?php

namespace App\Imports;

use App\Enums\RowReason;
use App\Imports\Reading\Record;
use DateTimeImmutable;
use DateTimeZone;

/** Turns one record into its mapped fields, or into the reason it is a bad row. Unmapped columns are dropped here. */
final readonly class RowMapper
{
    public const int MIN_RATING = 0;

    public const int MAX_RATING = 100;

    private const string DATE = '/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::(\d{2})(?:\.\d{1,9})?)?(Z|[+-]\d{2}:?\d{2})?)?$/';

    public function __construct(private ColumnMapping $mapping, private int $maxTextChars) {}

    public function map(Record $record): MappedRow
    {
        if ($record->values === null) {
            return new MappedRow($record->line, $record->problem ?? RowReason::MalformedRow, next: $record->next);
        }

        $cell = fn (?string $column): string => $column === null ? '' : trim($record->values[$column] ?? '');
        $bad = fn (RowReason $reason): MappedRow => new MappedRow($record->line, $reason, next: $record->next);

        $text = $cell($this->mapping->text);

        if ($text === '') {
            return $bad(RowReason::MissingText);
        }

        if (mb_strlen($text) > $this->maxTextChars) {
            return $bad(RowReason::TextTooLong);
        }

        $date = self::date($cell($this->mapping->date));

        if ($date === false) {
            return $bad(RowReason::InvalidDate);
        }

        $rating = $cell($this->mapping->rating);

        if ($rating !== '' && (preg_match('/^\d{1,3}$/', $rating) !== 1 || (int) $rating < self::MIN_RATING || (int) $rating > self::MAX_RATING)) {
            return $bad(RowReason::InvalidRating);
        }

        $language = $cell($this->mapping->language);
        $labels = [];

        foreach ($this->mapping->labels as $column) {
            $label = Personal::label($cell($column));

            if ($label !== null) {
                $labels[$column] = $label;
            }
        }

        ksort($labels);

        return new MappedRow(
            $record->line,
            null,
            $text,
            Personal::externalId($cell($this->mapping->externalId)),
            $date,
            $rating === '' ? null : (int) $rating,
            preg_match('/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8}){0,3}$/', $language) === 1 ? strtolower($language) : null,
            $labels,
            $record->next,
        );
    }

    /**
     * An ISO 8601 date, or date and time, as UTC; a value without an offset is read as UTC. Null
     * for no value, false for one that is not a date. Day-first and month-first forms are not guessed.
     */
    private static function date(string $value): string|false|null
    {
        if ($value === '') {
            return null;
        }

        if (preg_match(self::DATE, $value, $parts) !== 1 || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return false;
        }

        $hour = (int) ($parts[4] ?? 0);
        $minute = (int) ($parts[5] ?? 0);
        $second = (int) (($parts[6] ?? '') === '' ? 0 : $parts[6]);

        if ($hour > 23 || $minute > 59 || $second > 59) {
            return false;
        }

        $offset = ($parts[7] ?? '') === '' || $parts[7] === 'Z' ? '+00:00' : $parts[7];

        try {
            $instant = new DateTimeImmutable(sprintf('%s-%s-%sT%02d:%02d:%02d%s', $parts[1], $parts[2], $parts[3], $hour, $minute, $second, $offset));
        } catch (\Exception) {
            return false;
        }

        return $instant->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
