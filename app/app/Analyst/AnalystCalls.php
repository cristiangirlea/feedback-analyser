<?php

namespace App\Analyst;

use App\Bridge\BridgeCalls;
use App\Masking\MaskingClock;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;
use JsonException;
use PhpAiBridge\BridgeException;
use PhpAiBridge\Client;
use PhpAiBridge\Job;
use Throwable;

/**
 * Calls to the analyst, which speaks the bridge's job protocol: the same client on the analyst's
 * address and token (ANALYST_URL, ANALYST_TOKEN, ANALYST_REQUEST_TIMEOUT_MS), a failure read as
 * BridgeCalls reads one, and the masking stage's waits between retries of a busy or unreachable
 * service (MASK_RETRIES, MASK_RETRY_BASE_MS, MASK_RETRY_MAX_MS). Nothing of the input leaves
 * this class but to the analyst; a failure is a code.
 */
final readonly class AnalystCalls
{
    // The container's name for the analyst's client; the bridge's is the class itself.
    public const string CLIENT = 'analyst.client';

    // How long a wait goes on past the analyst's deadline for the job, in milliseconds.
    public const int POLL_MARGIN_MS = 2000;

    // Why a call failed, as a code: the run's record keeps it.
    public const string NOT_CONFIGURED = 'analyst_not_configured';

    public const string BUSY = 'analyst_busy';

    public const string UNREACHABLE = 'analyst_unreachable';

    public const string REFUSED = 'analyst_refused';

    public const string UNAVAILABLE = 'analyst_unavailable';

    public const string FAILED = 'analyst_failed';

    public const string SLOW = 'analyst_slow';

    public function __construct(private Container $container, private MaskingClock $clock) {}

    // The client the container binds, built from the settings when the app boots its providers.
    public static function makeClient(mixed $url, #[\SensitiveParameter] mixed $token, mixed $requestTimeoutMs): Client
    {
        if (! is_string($url) || $url === '' || ! is_string($token) || $token === '') {
            throw new InvalidArgumentException('ANALYST_URL and ANALYST_TOKEN must be set.');
        }

        return new Client($url, $token, is_numeric($requestTimeoutMs) ? (int) $requestTimeoutMs : 2000);
    }

    // The analyst's client, or null when its settings are missing or malformed.
    public function client(): ?Client
    {
        try {
            $client = $this->container->make(self::CLIENT);
        } catch (Throwable $e) {
            if (! $e instanceof InvalidArgumentException) {
                throw $e;
            }

            return null;
        }

        return $client instanceof Client ? $client : null;
    }

    public static function requestTimeout(): int
    {
        $timeout = Config::get('analyst.request_timeout_ms');

        return is_numeric($timeout) ? (int) $timeout : 2000;
    }

    // Milliseconds one call may take from its submission to its answer.
    public static function callMs(int $taskTimeoutMs): int
    {
        return self::requestTimeout() + $taskTimeoutMs + self::POLL_MARGIN_MS;
    }

    /**
     * Whether one call, which may take the whole of callMs(), still ends inside the run.
     *
     * @phpstan-impure
     */
    public function fits(float $deadline, int $callMs): bool
    {
        return (int) floor(($deadline - BridgeCalls::MARGIN - $this->clock->now()) * 1000) >= $callMs + 100;
    }

    /**
     * One task, retried under the same idempotency key while the analyst is busy or out of reach,
     * and waited for until it ends or the deadline comes.
     *
     * @param  array<string, mixed>  $input
     * @param  float  $deadline  clock time in seconds by which every wait has ended
     * @return array<mixed>|string the result, or the code of the failure
     */
    public function call(Client $client, string $task, array $input, int $taskTimeoutMs, string $key, float $deadline): array|string
    {
        $retries = max(0, Config::integer('masking.retries'));
        $tries = 0;
        $job = null;

        while ($job === null) {
            try {
                $job = $client->submit($task, $input, $taskTimeoutMs, $key);
            } catch (BridgeException $e) {
                if ($task === 'themes.name' && $e->errorCode === 'http_error') {
                    if (in_array($e->httpStatus, [401, 403, 404], true) || ($e->httpStatus >= 300 && $e->httpStatus < 400)) {
                        return self::UNAVAILABLE;
                    }
                    if ($e->httpStatus === 422) {
                        return self::REFUSED;
                    }
                }
                $kind = BridgeCalls::kindOf($e, submitting: true);

                if ($kind === 'refused') {
                    return self::REFUSED;
                }

                if (! in_array($kind, ['busy', 'transient'], true)) {
                    return self::UNREACHABLE;
                }

                if (! $this->backOff(++$tries, $retries, $kind === 'busy' ? $e->retryAfterSeconds : null, $deadline)) {
                    return $kind === 'busy' ? self::BUSY : self::UNREACHABLE;
                }
            } catch (InvalidArgumentException|JsonException) {
                // The client refused the request itself, as one past the protocol's size.
                return self::REFUSED;
            }
        }

        while (! $job->isTerminal()) {
            $budget = (int) floor(($deadline - BridgeCalls::MARGIN - $this->clock->now()) * 1000) - self::requestTimeout();

            if ($budget < 1) {
                return self::SLOW;
            }

            try {
                $job = $client->wait($job->id, min($budget, $taskTimeoutMs + self::POLL_MARGIN_MS));
            } catch (BridgeException $e) {
                $kind = BridgeCalls::kindOf($e, submitting: false);

                if ($kind === 'slow') {
                    return self::SLOW;
                }

                if (! in_array($kind, ['busy', 'transient'], true) || ! $this->backOff(++$tries, $retries, null, $deadline)) {
                    return self::UNREACHABLE;
                }
            }
        }

        return self::read($job);
    }

    /**
     * @return array<mixed>|string
     */
    private static function read(Job $job): array|string
    {
        if ($job->status === 'succeeded') {
            return is_array($job->result) ? $job->result : self::FAILED;
        }

        $code = is_string($job->error['code'] ?? null) ? $job->error['code'] : '';

        return $job->status === 'timed_out' || $code === 'deadline_exceeded' ? self::SLOW : self::FAILED;
    }

    // Waits before a retry: doubling from the base, or what the service asked for. False when the retries are spent or the deadline would pass.
    private function backOff(int $try, int $retries, ?int $retryAfter, float $deadline): bool
    {
        if ($try > $retries) {
            return false;
        }

        $ms = min(Config::integer('masking.retry_max_ms'), max(1, Config::integer('masking.retry_base_ms')) * (2 ** ($try - 1)));
        $ms = $retryAfter !== null ? max($ms, $retryAfter * 1000) : $ms;

        if (! $this->fits($deadline - $ms / 1000, self::requestTimeout())) {
            return false;
        }

        $this->clock->sleep($ms);

        return true;
    }
}
