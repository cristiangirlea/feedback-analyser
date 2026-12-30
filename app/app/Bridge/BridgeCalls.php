<?php

namespace App\Bridge;

use App\Masking\MaskingClock;
use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;
use PhpAiBridge\BridgeException;
use PhpAiBridge\Client;
use PhpAiBridge\Transport;
use Throwable;

/**
 * What every stage that sends work to the bridge shares: its client, what a failure of the client
 * means, and the waits between retries of a busy or unreachable bridge (MASK_RETRIES,
 * MASK_RETRY_BASE_MS, MASK_RETRY_MAX_MS, MASK_PAUSE_SECONDS). README.md, "Masking", has the rules.
 */
final readonly class BridgeCalls
{
    // Leaves the worker this much of a run, in seconds, after the last wait.
    public const float MARGIN = 1.0;

    // Why a stage paused, for the log: codes only.
    public const string BUSY = 'bridge_busy';

    public const string UNREACHABLE = 'bridge_unreachable';

    // The longest request timeout the client takes.
    public const int MAX_REQUEST_TIMEOUT_MS = 300_000;

    // White space as the bridge strips it (Unicode spaces, separators and the C0 and C1 ones), which PHP's trim() does not.
    public const string WHITESPACE = " \t\n\r\v\f\x1C\x1D\x1E\x1F\u{85}\u{A0}\u{1680}\u{180E}"
        ."\u{2000}\u{2001}\u{2002}\u{2003}\u{2004}\u{2005}\u{2006}\u{2007}\u{2008}\u{2009}\u{200A}"
        ."\u{2028}\u{2029}\u{202F}\u{205F}\u{3000}";

    private const string BLANK = '['.self::WHITESPACE.']';

    public function __construct(private Container $container, private MaskingClock $clock) {}

    // The bridge's client, or null when the provider refuses a missing or malformed BRIDGE_* setting; its message names the setting, and the code says enough.
    public function client(): ?Client
    {
        try {
            return $this->container->make(Client::class);
        } catch (Throwable $e) {
            if (! $e instanceof InvalidArgumentException) {
                throw $e;
            }

            return null;
        }
    }

    /**
     * A client of the same bridge for a step whose requests must end inside a budget: each request
     * may take the configured request timeout, or what `$left` gives when that is less. `$left` is
     * read once the settings and the transport are resolved, just before the client is made. It
     * sends through the bound Transport when there is one, and otherwise as the shared client does.
     * Null as client() is, and when nothing is left.
     *
     * @param  Closure(): int  $left  milliseconds left of the budget
     * @return array{Client, int, int}|null the client, the milliseconds left and each request's timeout
     */
    public function clientWithin(Closure $left): ?array
    {
        if ($this->client() === null) {
            return null;
        }

        $config = $this->container->make(Repository::class);
        $url = $config->get('ai_bridge.url');
        $token = $config->get('ai_bridge.token');

        if (! is_string($url) || ! is_string($token)) {
            return null;
        }

        $transport = $this->container->bound(Transport::class) ? $this->container->make(Transport::class) : null;
        $configured = self::requestTimeout();
        $remaining = $left();

        if ($remaining < 1) {
            return null;
        }

        $timeout = max(1, min(self::MAX_REQUEST_TIMEOUT_MS, $configured, $remaining));

        try {
            return [new Client($url, $token, $timeout, $transport instanceof Transport ? $transport : null), $remaining, $timeout];
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    // Milliseconds one request to the bridge may take.
    public static function requestTimeout(): int
    {
        $timeout = Config::get('ai_bridge.request_timeout_ms');

        return is_numeric($timeout) ? (int) $timeout : 2000;
    }

    // The text without the white space the bridge strips at its start, or at its end.
    public static function trimStart(string $text): string
    {
        return (string) preg_replace('/^'.self::BLANK.'+/u', '', $text);
    }

    public static function trimEnd(string $text): string
    {
        return (string) preg_replace('/'.self::BLANK.'+$/u', '', $text);
    }

    // White space alone holds nothing for a model, and neither the client nor the bridge takes it.
    public static function blank(string $text): bool
    {
        return trim($text) === '' || preg_match('/^'.self::BLANK.'*$/u', $text) === 1;
    }

    /**
     * Whether one submission, which may take the whole request timeout, still ends inside the run.
     *
     * @phpstan-impure
     */
    public function fits(float $deadline, int $requestTimeout): bool
    {
        return (int) floor(($deadline - self::MARGIN - $this->clock->now()) * 1000) >= $requestTimeout + 100;
    }

    /**
     * What a failure of the client means: `busy` (no job was made), `transient` (the bridge
     * could not be reached or answered in time), `slow` (the local wait ran out), `lost` (the
     * job is gone), `refused` (the bridge refused the texts), or `down`: anything else, which
     * says nothing about the texts (its own fault, a refused token or header, a setting, or
     * something else answering at its address).
     */
    public static function kindOf(BridgeException $e, bool $submitting): string
    {
        return match (true) {
            $e->errorCode === 'transport_error' => 'transient',
            $e->errorCode === 'wait_timeout' => 'slow',
            $e->errorCode !== 'http_error' => 'down',
            in_array($e->httpStatus, [429, 503], true) => 'busy',
            $e->httpStatus === 408 => 'transient',
            $e->httpStatus === 404 => $submitting ? 'down' : 'lost',
            in_array($e->httpStatus, [400, 413], true) && $submitting => 'refused',
            default => 'down',
        };
    }

    /**
     * After a busy, unreachable or slow bridge: null to try again after the wait, a pause once
     * the retries are spent or the bridge asks for longer than a retry may wait, or later when
     * the wait would pass the run's deadline. A busy bridge, and an unreachable one when
     * `$unreachableToo`, whose wait leaves too little of the run for the next submission
     * (`$thenMs`, when given) pauses for at least that wait.
     *
     * @return array{string|null, int}|null the pause's code (null for later) and its seconds
     */
    public function retryOrStop(string $kind, ?int $retryAfter, int &$transient, int $retries, float $deadline, int $thenMs = 0, bool $unreachableToo = false): ?array
    {
        $retryAfter = $kind === 'busy' ? $retryAfter : null;

        if (++$transient > $retries || ($retryAfter !== null && $retryAfter * 1000 > Config::integer('masking.retry_max_ms'))) {
            return [
                $kind === 'busy' ? self::BUSY : self::UNREACHABLE,
                max(1, min(300, $retryAfter ?? Config::integer('masking.pause_seconds'))),
            ];
        }

        $ms = self::waitMs($transient, $retryAfter);

        // Requeued at once, the next run would meet the same bridge again with its retries counted from zero.
        if (($kind === 'busy' || ($kind === 'transient' && $unreachableToo)) && $thenMs > 0 && ! $this->fits($deadline - $ms / 1000, $thenMs)) {
            return [$kind === 'busy' ? self::BUSY : self::UNREACHABLE, max(1, (int) ceil($ms / 1000))];
        }

        return $this->backOff($ms, $deadline) ? null : [null, 0];
    }

    // The wait before a retry: doubling from the base, or what the bridge asked for.
    private static function waitMs(int $try, ?int $retryAfter): int
    {
        $base = max(1, Config::integer('masking.retry_base_ms'));
        $ms = min(Config::integer('masking.retry_max_ms'), $base * (2 ** max(0, $try - 1)));

        return $retryAfter !== null ? max($ms, $retryAfter * 1000) : $ms;
    }

    // Waits before a retry. False when that would pass the deadline.
    private function backOff(int $ms, float $deadline): bool
    {
        if ($this->clock->now() + $ms / 1000 + self::MARGIN >= $deadline) {
            return false;
        }

        $this->clock->sleep($ms);

        return true;
    }
}
