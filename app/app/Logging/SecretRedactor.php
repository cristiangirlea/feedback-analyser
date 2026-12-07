<?php

namespace App\Logging;

use App\Support\Secret;
use Illuminate\Database\QueryException;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use PDOException;
use Throwable;

/**
 * Removes secrets from a log record: values under a sensitive key, any API
 * token that appears in text (its visible prefix is kept), and the values an
 * exception carries.
 */
final class SecretRedactor implements ProcessorInterface
{
    public const string REPLACEMENT = '[redacted]';

    private const string SENSITIVE_KEY = '/pass(word|phrase)?|secret|token|authori[sz]ation|api[_-]?key|cookie/i';

    private const int MAX_FRAMES = 30;

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            message: self::text($record->message),
            context: $this->values($record->context),
            extra: $this->values($record->extra),
        );
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private function values(array $values): array
    {
        foreach ($values as $key => $value) {
            if (is_string($key) && preg_match(self::SENSITIVE_KEY, $key) === 1) {
                $values[$key] = self::REPLACEMENT;
            } elseif (is_array($value)) {
                $values[$key] = $this->values($value);
            } elseif (is_string($value)) {
                $values[$key] = self::text($value);
            } elseif ($value instanceof Throwable) {
                $values[$key] = self::flatten($value);
            }
        }

        return $values;
    }

    /**
     * An exception as plain data: where it happened, never the argument values of its frames
     * nor the values bound to a statement. Safe to hand to any logger, tapped or not.
     *
     * @return array<string, mixed>
     */
    public static function flatten(Throwable $e): array
    {
        $frames = array_map(
            fn (array $frame): string => ($frame['file'] ?? '[internal]').':'.($frame['line'] ?? 0),
            array_slice($e->getTrace(), 0, self::MAX_FRAMES),
        );

        return [
            'class' => $e::class,
            'message' => self::message($e),
            'at' => $e->getFile().':'.$e->getLine(),
            'trace' => $frames,
            'previous' => $e->getPrevious() === null ? null : self::flatten($e->getPrevious()),
        ];
    }

    // A database error's own message repeats the values it was given (an email, a password hash).
    public static function message(Throwable $e): string
    {
        if ($e instanceof QueryException) {
            return 'SQLSTATE['.$e->getCode().'] '.$e->getSql();
        }

        if ($e instanceof PDOException) {
            return 'SQLSTATE['.$e->getCode().']';
        }

        return self::text($e->getMessage());
    }

    private static function text(string $text): string
    {
        return preg_replace(Secret::ANYWHERE, '$1_'.self::REPLACEMENT, $text) ?? self::REPLACEMENT;
    }
}
