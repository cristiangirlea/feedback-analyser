<?php

declare(strict_types=1);

namespace Citable\Retrieval\Exceptions;

final class AnswerFailed extends RetrievalException
{
    public const string FAILED = 'failed';

    public const string TIMED_OUT = 'timed_out';

    public const string BUSY = 'busy';

    public const string UNREACHABLE = 'unreachable';

    public const string MALFORMED = 'malformed';

    private const array MESSAGES = [
        self::FAILED => 'The writer failed.',
        self::TIMED_OUT => 'The writer did not answer within its time budget.',
        self::BUSY => 'The writer is busy.',
        self::UNREACHABLE => 'The writer could not be reached.',
        self::MALFORMED => 'The writer returned a malformed answer.',
    ];

    public readonly string $reason;

    public function __construct(#[\SensitiveParameter] string $reason)
    {
        $this->reason = isset(self::MESSAGES[$reason]) ? $reason : self::FAILED;

        parent::__construct(self::MESSAGES[$this->reason]);
    }

    public function timedOut(): bool
    {
        return $this->reason === self::TIMED_OUT;
    }
}
