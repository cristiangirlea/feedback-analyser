<?php

namespace App\Masking;

use App\Enums\RowReason;

/**
 * What became of one text at the bridge. Masked: the masked text and its spans, with offsets
 * in characters of the whole original. Quarantined: a reason code for the row. Paused: the
 * bridge as a whole is out of reach or full, so the import waits. Later: the run's time is up
 * before an answer came; the next run asks again with the same keys. Never the original text.
 */
final readonly class MaskOutcome
{
    public const string MASKED = 'masked';

    public const string QUARANTINED = 'quarantined';

    public const string PAUSED = 'paused';

    public const string LATER = 'later';

    // Why an import was paused, for the log: codes only.
    public const string BRIDGE_BUSY = 'bridge_busy';

    public const string BRIDGE_UNREACHABLE = 'bridge_unreachable';

    public const string BRIDGE_UNAVAILABLE = 'bridge_unavailable';

    public const string BRIDGE_NOT_CONFIGURED = 'bridge_not_configured';

    /**
     * @param  list<array{start: int, end: int, label: string, source: string, score: float, model: string}>  $spans  `model` is what the bridge says masked that text
     */
    private function __construct(
        public string $kind,
        public string $maskedText = '',
        public array $spans = [],
        public ?RowReason $reason = null,
        public ?string $pauseReason = null,
        public int $delaySeconds = 0,
    ) {}

    /**
     * @param  list<array{start: int, end: int, label: string, source: string, score: float, model: string}>  $spans
     */
    public static function masked(string $maskedText, array $spans): self
    {
        return new self(self::MASKED, $maskedText, $spans);
    }

    public static function quarantined(RowReason $reason): self
    {
        return new self(self::QUARANTINED, reason: $reason);
    }

    public static function paused(string $reason, int $delaySeconds): self
    {
        return new self(self::PAUSED, pauseReason: $reason, delaySeconds: $delaySeconds);
    }

    public static function later(): self
    {
        return new self(self::LATER);
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['kind' => $this->kind, 'reason' => $this->reason?->value, 'pause' => $this->pauseReason];
    }
}
