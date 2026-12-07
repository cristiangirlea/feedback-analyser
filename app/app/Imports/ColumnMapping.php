<?php

namespace App\Imports;

use App\Imports\Reading\Text;
use Illuminate\Validation\ValidationException;

/**
 * Which column of a file plays which of the fixed roles: the comment text, and optionally the
 * external id, the date, the rating, the language and up to five label columns. A column is a
 * CSV header or a JSON key path. Every other column is dropped while the file is read.
 *
 * A mapping is checked by hand, and not by rules that walk what was sent: an error names one
 * of the fixed fields below and never a key or a value of the client's.
 */
final readonly class ColumnMapping
{
    public const int MAX_LABELS = 5;

    private const array ROLES = ['text', 'external_id', 'date', 'rating', 'language', 'labels'];

    private const string NOT_A_NAME = 'A column name is text of at most 64 characters, without control characters.';

    /**
     * @param  list<string>  $labels
     */
    private function __construct(
        public string $text,
        public ?string $externalId,
        public ?string $date,
        public ?string $rating,
        public ?string $language,
        public array $labels,
    ) {}

    /**
     * From a request or from what was saved; anything that is not a mapping is a field error.
     *
     * @param  array<array-key, mixed>  $given
     *
     * @throws ValidationException
     */
    public static function from(array $given, string $field = 'column_mapping'): self
    {
        $errors = [];

        if (array_diff(array_keys($given), self::ROLES) !== []) {
            $errors[$field][] = 'A mapping has the roles text, external_id, date, rating, language and labels, and no other.';
        }

        $single = [];

        foreach (['text', 'external_id', 'date', 'rating', 'language'] as $role) {
            $value = $given[$role] ?? null;
            $single[$role] = null;

            if ($value === null) {
                if ($role === 'text') {
                    $errors["{$field}.text"][] = 'Choose which column holds the comment text.';
                }
            } elseif (! is_string($value) || ! Text::isName($value)) {
                $errors["{$field}.{$role}"][] = self::NOT_A_NAME;
            } else {
                $single[$role] = $value;
            }
        }

        $labels = $given['labels'] ?? [];

        if (! is_array($labels) || ! array_is_list($labels) || count($labels) > self::MAX_LABELS) {
            $errors["{$field}.labels"][] = 'Labels are a list of at most '.self::MAX_LABELS.' columns.';
            $labels = [];
        } elseif (! array_all($labels, fn (mixed $label): bool => is_string($label) && Text::isName($label))) {
            $errors["{$field}.labels"][] = self::NOT_A_NAME;
            $labels = [];
        }

        $chosen = [...array_filter($single, is_string(...)), ...$labels];

        if ($errors === [] && count(array_unique($chosen)) !== count($chosen)) {
            $errors[$field][] = 'A column can have one role only.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return new self((string) $single['text'], $single['external_id'], $single['date'], $single['rating'], $single['language'], $labels);
    }

    /**
     * What was saved on a source or an import, or null when none was chosen yet.
     *
     * @param  array<array-key, mixed>|null  $saved
     */
    public static function saved(?array $saved): ?self
    {
        if ($saved === null || ! isset($saved['text'])) {
            return null;
        }

        try {
            return self::from($saved);
        } catch (ValidationException) {
            return null;
        }
    }

    /**
     * @return list<string>
     */
    public function columns(): array
    {
        return array_values(array_filter(
            [$this->text, $this->externalId, $this->date, $this->rating, $this->language, ...$this->labels],
            fn (?string $column): bool => $column !== null,
        ));
    }

    /**
     * The columns whose values are stored as they are, so they must not hold personal data or
     * free text, by the fixed field an error about them names.
     *
     * @return array<string, list<string>> field => columns
     */
    public function storedUnmasked(): array
    {
        return array_filter(['external_id' => $this->externalId === null ? [] : [$this->externalId], 'labels' => $this->labels]);
    }

    /**
     * @return array{text: string, external_id: string|null, date: string|null, rating: string|null, language: string|null, labels: list<string>}
     */
    public function toArray(): array
    {
        return [
            'text' => $this->text,
            'external_id' => $this->externalId,
            'date' => $this->date,
            'rating' => $this->rating,
            'language' => $this->language,
            'labels' => $this->labels,
        ];
    }
}
