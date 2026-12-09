<?php

namespace App\Exceptions;

use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * APP_KEY is empty or not a valid key. A request that meets it at start-up answers 503, as
 * readiness does, and the reason still reaches the log: the framework reports nothing that
 * extends its own HTTP exception, so this one does not.
 */
final class UnusableApplicationKey extends RuntimeException implements HttpExceptionInterface
{
    public function __construct()
    {
        parent::__construct('APP_KEY is empty or not a valid key; `php artisan key:generate --show` prints one.');
    }

    public function getStatusCode(): int
    {
        return 503;
    }

    /**
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        return [];
    }
}
