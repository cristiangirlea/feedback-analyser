<?php

namespace App\Masking;

use App\Enums\RowReason;

/**
 * What became of one row's texts at the bridge. Masked: the masked comment and its spans, with
 * offsets in characters of the whole original and of the masked comment, and each extra text
 * masked with whether anything was found in it. Quarantined: a reason code for the row.
 * Faulted: the bridge's job ended in a way that may say nothing about the text (a crash, a restart, its deadline); the caller counts
 * it toward the retries, past which a person decides. Interrupted: the job ended for a reason of
 * the bridge as a whole (a restart, a worker that never started), so the row is not charged, its
 * next job has a new key, and the import waits. Paused: the bridge as a whole is out of reach,
 * full or failing, so the import waits. Later: the run's time is up before an answer came; the next run asks again
 * with the same keys. Never the original text.
 */
final readonly class MaskOutcome
{
    public const string MASKED = 'masked';

    public const string QUARANTINED = 'quarantined';

    public const string FAULTED = 'faulted';

    public const string INTERRUPTED = 'interrupted';

    public const string PAUSED = 'paused';

    public const string LATER = 'later';

    // Why an import was paused, for the log: codes only.
    public const string BRIDGE_BUSY = 'bridge_busy';

    public const string BRIDGE_UNREACHABLE = 'bridge_unreachable';

    public const string BRIDGE_UNAVAILABLE = 'bridge_unavailable';

    public const string BRIDGE_NOT_CONFIGURED = 'bridge_not_configured';

    // Every job of the run ended without an answer while no row was masked.
    public const string BRIDGE_FAILING = 'bridge_failing';

    // A job ended for a reason of the bridge as a whole, not of the row.
    public const string BRIDGE_INTERRUPTED = 'bridge_interrupted';

    // The model files' revision and hashes cannot be read, so a span could not say which model made it.
    public const string PROVENANCE_MISSING = 'model_provenance_missing';

    /**
     * @param  list<array{start: int, end: int, masked_start: int, masked_end: int, label: string, source: string, score: float, model: string}>  $spans  `start` and `end` in the original, `masked_*` in the masked text; `model` is what the bridge says masked that text
     * @param  array<string, array{text: string, found: bool}>  $extras
     */
    private function __construct(
        public string $kind,
        public string $maskedText = '',
        public array $spans = [],
        public array $extras = [],
        public ?RowReason $reason = null,
        public ?string $pauseReason = null,
        public int $delaySeconds = 0,
    ) {}

    /**
     * @param  list<array{start: int, end: int, masked_start: int, masked_end: int, label: string, source: string, score: float, model: string}>  $spans
     * @param  array<string, array{text: string, found: bool}>  $extras
     */
    public static function masked(string $maskedText, array $spans, array $extras = []): self
    {
        return new self(self::MASKED, $maskedText, $spans, $extras);
    }

    public static function quarantined(RowReason $reason): self
    {
        return new self(self::QUARANTINED, reason: $reason);
    }

    // The reason the import is held for, and the row quarantined for if a person skips it.
    public static function faulted(RowReason $reason): self
    {
        return new self(self::FAULTED, reason: $reason);
    }

    public static function interrupted(int $delaySeconds): self
    {
        return new self(self::INTERRUPTED, pauseReason: self::BRIDGE_INTERRUPTED, delaySeconds: $delaySeconds);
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
