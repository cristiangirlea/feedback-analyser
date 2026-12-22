<?php

namespace App\Embedding;

/**
 * What became of one batch of texts at the bridge. Embedded: the model the bridge named and one
 * checked vector per text. Wrong: the answer was not one vector of the right shape per text, so
 * nothing of it is stored. Faulted: the job ended without an answer (its deadline, a crash, a
 * failed task). Interrupted: the bridge as a whole ended the job (a restart, a cancel). Paused: the
 * bridge is out of reach, full, failing or not configured. Later: the run's time is up. Never text.
 */
final readonly class EmbedOutcome
{
    public const string EMBEDDED = 'embedded';

    public const string WRONG = 'wrong';

    public const string FAULTED = 'faulted';

    public const string INTERRUPTED = 'interrupted';

    public const string PAUSED = 'paused';

    public const string LATER = 'later';

    /**
     * @param  list<list<float>>  $vectors
     */
    private function __construct(
        public string $kind,
        public string $model = '',
        public array $vectors = [],
        public ?string $pauseReason = null,
        public int $delaySeconds = 0,
    ) {}

    /**
     * @param  list<list<float>>  $vectors
     */
    public static function embedded(string $model, array $vectors): self
    {
        return new self(self::EMBEDDED, $model, $vectors);
    }

    public static function wrong(): self
    {
        return new self(self::WRONG);
    }

    public static function faulted(): self
    {
        return new self(self::FAULTED);
    }

    public static function interrupted(): self
    {
        return new self(self::INTERRUPTED);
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
        return ['kind' => $this->kind, 'pause' => $this->pauseReason];
    }
}
