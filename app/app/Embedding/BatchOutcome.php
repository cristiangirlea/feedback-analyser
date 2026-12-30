<?php

namespace App\Embedding;

use PhpAiBridge\ClassifyResult;

final readonly class BatchOutcome
{
    public const string ACCEPTED = 'accepted';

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
        public ?ClassifyResult $classification = null,
    ) {}

    /**
     * @param  list<list<float>>  $vectors
     */
    public static function embedded(string $model, array $vectors): self
    {
        return new self(self::ACCEPTED, $model, $vectors);
    }

    public static function classified(ClassifyResult $answer): self
    {
        return new self(self::ACCEPTED, $answer->model, classification: $answer);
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
