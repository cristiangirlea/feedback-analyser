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

    public const array SCALARS = ['q', 'question', 'part', 'theme', 'theme_sentiment', 'source', 'import', 'from', 'to', 'rating', 'language', 'cursor', 'per_page'];

    // An index written one way only, and short enough to be a number on every platform.
    private const string LABEL_KEY = '/^label\[(0|[1-9][0-9]{0,17})\]\[(name|value)\]$/D';

    /**
     * @param  array<string, string>  $scalars  each key given, with its value
     * @param  list<array{name?: string, value?: string}>  $labels  the label pairs in the order of their indices
     */
    private function __construct(public array $scalars, public array $labels) {}

    public static function fromRequest(Request $request): self
    {
        $raw = $request->server->get('QUERY_STRING');

        return self::parse(is_string($raw) ? $raw : '');
    }

    public static function parse(string $raw): self
    {
        $scalars = [];
        $pairs = [];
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

            if (in_array($field, self::SCALARS, true)) {
                if ($key !== $field || array_key_exists($field, $scalars) || ! mb_check_encoding($value, 'UTF-8')) {
                    throw ValidationException::withMessages([$field => ["The {$field} field must be given once, as text."]]);
                }
                $scalars[$field] = $value;
            } elseif ($field === 'label') {
                if (preg_match(self::LABEL_KEY, $key, $match) !== 1 || isset($pairs[(int) $match[1]][$match[2]]) || ! mb_check_encoding($value, 'UTF-8')) {
                    CommentFilter::refuseLabels();
                }
                $pairs[(int) $match[1]][$match[2]] = $value;
            }
        }
        ksort($pairs);

        return new self($scalars, array_values($pairs));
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
