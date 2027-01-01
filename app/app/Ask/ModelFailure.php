<?php

namespace App\Ask;

use RuntimeException;

final class ModelFailure extends RuntimeException
{
    public const string NOT_CONFIGURED = 'model_not_configured';

    public const string UNREACHABLE = 'model_unreachable';

    public const string SLOW = 'model_slow';

    public const string BUSY = 'model_busy';

    public const string REFUSED = 'model_refused';

    public const string INVALID = 'model_invalid_answer';

    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
