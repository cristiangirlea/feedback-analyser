<?php

namespace App\Ask;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Client\PendingRequest;
use Laravel\Ai\Gateway\OpenAiCompatible\OpenAiCompatibleGateway;
use Laravel\Ai\Providers\Provider;
use Throwable;

final class ModelGateway extends OpenAiCompatibleGateway
{
    public function __construct(Dispatcher $events, private readonly int $deadline)
    {
        parent::__construct($events);
    }

    // The SDK otherwise retries busy responses that carry Retry-After.
    protected function retryAfterSeconds(#[\SensitiveParameter] Throwable $exception): ?int
    {
        return null;
    }

    protected function client(#[\SensitiveParameter] Provider $provider, ?int $timeout = null): PendingRequest
    {
        $client = parent::client($provider, $timeout)->withoutRedirecting();
        $left = intdiv($this->deadline - hrtime(true), 1_000_000);
        if ($left < 1) {
            throw new ModelFailure(ModelFailure::SLOW);
        }

        // The SDK takes whole seconds, but the second attempt gets only the milliseconds left.
        return $client->withOptions(['timeout' => $left / 1000]);
    }
}
