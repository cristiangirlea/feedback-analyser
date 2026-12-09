<?php

namespace App\Comments;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The comment list's query string, read from the raw string the request arrived with and not
 * from PHP's reading of it, which keeps the last of a repeated key and numbers `label[]` itself.
 * Each scalar key is read at most once, and a label pair only as `label[<n>][name]` and
 * `label[<n>][value]`, each once. Keys of no part of the list are left alone.
 */
final readonly class ListQuery
{
    // Kept exactly as sent; the others lose surrounding white space, and an empty one is no value.
    public const array AS_SENT = ['q'];

    public const array SCALARS = ['q', 'source', 'import', 'from', 'to', 'rating', 'language', 'cursor', 'per_page'];

    // An index written one way only, and short enough to be a number on every platform.
    private const string LABEL_KEY = '/^label\[(0|[1-9][0-9]{0,17})\]\[(name|value)\]$/D';

    /**
     * @param  array<string, string>  $scalars  each key given, with its value
     * @param  list<array{name?: string, value?: string}>  $labels  the label pairs in the order of their indices
     * @param  array<string, string>  $refused  each field that could not be read, with the reason; its value is left out
     */
    private function __construct(public array $scalars, public array $labels, public array $refused) {}

    public static function fromRequest(Request $request): self
    {
        $raw = $request->server->get('QUERY_STRING');

        return self::parse(is_string($raw) ? $raw : '');
    }

    public static function parse(string $raw): self
    {
        $scalars = [];
        $pairs = [];
        $refused = [];
        foreach (explode('&', $raw) as $part) {
            if ($part === '') {
                continue;
            }
            [$key, $value] = array_pad(explode('=', $part, 2), 2, '');
            // Decoded as a form is, the way the page's address was written.
            $key = urldecode($key);
            $value = urldecode($value);
            $field = strstr($key, '[', true);
            $field = $field === false ? $key : $field;

            if (isset($refused[$field])) {
                continue;
            }
            if (in_array($field, self::SCALARS, true)) {
                if ($key !== $field || array_key_exists($field, $scalars) || ! mb_check_encoding($value, 'UTF-8')) {
                    $refused[$field] = "The {$field} field must be given once, as text.";
                    unset($scalars[$field]);

                    continue;
                }
                $scalars[$field] = $value;
            } elseif ($field === 'label') {
                if (preg_match(self::LABEL_KEY, $key, $match) !== 1 || isset($pairs[(int) $match[1]][$match[2]]) || ! mb_check_encoding($value, 'UTF-8')) {
                    $refused['label'] = CommentFilter::LABELS_REFUSAL;
                    $pairs = [];

                    continue;
                }
                $pairs[(int) $match[1]][$match[2]] = $value;
            }
        }
        ksort($pairs);

        return new self($scalars, array_values($pairs), $refused);
    }

    // Refused when any field could not be read: each such field named, none of their values.
    public function check(): void
    {
        if ($this->refused !== []) {
            throw ValidationException::withMessages(array_map(fn (string $reason): array => [$reason], $this->refused));
        }
    }

    /**
     * The scalar values as the filter reads them: trimmed and left out when empty, but for the
     * fields read as sent.
     *
     * @return array<string, string>
     */
    public function values(): array
    {
        $values = [];
        foreach ($this->scalars as $field => $value) {
            $value = in_array($field, self::AS_SENT, true) ? $value : Str::trim($value);
            if ($value !== '' || in_array($field, self::AS_SENT, true)) {
                $values[$field] = $value;
            }
        }

        return $values;
    }
}
