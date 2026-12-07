<?php

declare(strict_types=1);

namespace Citable\Retrieval\Exceptions;

/**
 * The database refused a statement of a search, or the search ran out of its time budget. It is
 * built from the SQLSTATE code alone: the driver's exception, whose message and trace can hold
 * the query words and the scope values, is never handed to it.
 */
final class SearchFailed extends RetrievalException
{
    /** PostgreSQL's code for a statement cancelled by its timeout. */
    public const string TIMED_OUT = '57014';

    /** PostgreSQL's code for a statement sent into a transaction that has already failed. */
    public const string CALLER_TRANSACTION_FAILED = '25P02';

    public readonly ?string $sqlState;

    public function __construct(mixed $sqlState)
    {
        $this->sqlState = is_string($sqlState) && preg_match('/\A[0-9A-Z]{5}\z/', $sqlState) === 1 ? $sqlState : null;

        parent::__construct(match ($this->sqlState) {
            null => 'The database refused the search.',
            self::TIMED_OUT => 'The search ran out of its time budget (SQLSTATE '.self::TIMED_OUT.').',
            self::CALLER_TRANSACTION_FAILED => 'The caller\'s transaction has already failed and must be rolled back before a search can run (SQLSTATE '.self::CALLER_TRANSACTION_FAILED.').',
            default => "The database refused the search (SQLSTATE {$this->sqlState}).",
        });
    }

    public function timedOut(): bool
    {
        return $this->sqlState === self::TIMED_OUT;
    }
}
