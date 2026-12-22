<?php

declare(strict_types=1);

namespace Citable\Retrieval\Exceptions;

/**
 * The rerank step of a search failed: the reranker threw, answered after its time budget, or gave
 * an answer the package does not accept. It is built from a reason code alone, so its message
 * never holds the query or a candidate's text, and the reranker's own exception is not attached.
 * Nothing of the reranker's answer is kept, and the search writes no record.
 */
final class RerankFailed extends RetrievalException
{
    /** The reranker threw, or failed for a reason it did not name. */
    public const string FAILED = 'failed';

    /** The reranker answered after the rerank budget, or said it ran out of it. */
    public const string TIMED_OUT = 'timed_out';

    /** The reranker's service is busy; for a host's reranker to say so. */
    public const string BUSY = 'busy';

    /** The reranker's service could not be reached; for a host's reranker to say so. */
    public const string UNREACHABLE = 'unreachable';

    /** The answer is not a list of scores. */
    public const string MALFORMED = 'malformed';

    /** The answer names its reranker with an empty name, control characters or more than 255 characters. */
    public const string INVALID_NAME = 'invalid_name';

    /** The answer scores a key that was not a candidate. */
    public const string UNKNOWN_KEY = 'unknown_key';

    /** The answer scores a candidate twice. */
    public const string REPEATED_KEY = 'repeated_key';

    /** The answer holds a score that is not a finite number. */
    public const string NOT_FINITE = 'not_finite';

    /** The answer leaves a candidate without a score. */
    public const string WRONG_COUNT = 'wrong_count';

    private const array MESSAGES = [
        self::FAILED => 'The reranker failed.',
        self::TIMED_OUT => 'The reranker did not answer within its time budget.',
        self::BUSY => 'The reranker is busy.',
        self::UNREACHABLE => 'The reranker could not be reached.',
        self::MALFORMED => 'The reranker\'s answer is not a list of scores.',
        self::INVALID_NAME => 'The reranker\'s answer does not name the reranker as 1 to 255 characters of text without control characters.',
        self::UNKNOWN_KEY => 'The reranker\'s answer scores a key that was not a candidate.',
        self::REPEATED_KEY => 'The reranker\'s answer scores a candidate more than once.',
        self::NOT_FINITE => 'The reranker\'s answer holds a score that is not a finite number.',
        self::WRONG_COUNT => 'The reranker\'s answer does not score every candidate.',
    ];

    /** One of the constants above; any other value becomes FAILED. */
    public readonly string $reason;

    public function __construct(string $reason)
    {
        $this->reason = isset(self::MESSAGES[$reason]) ? $reason : self::FAILED;

        parent::__construct(self::MESSAGES[$this->reason]);
    }

    public function timedOut(): bool
    {
        return $this->reason === self::TIMED_OUT;
    }
}
