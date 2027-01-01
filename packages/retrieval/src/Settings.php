<?php

declare(strict_types=1);

namespace Citable\Retrieval;

use Citable\Retrieval\Exceptions\InvalidConfiguration;

/** The package's settings, checked once when they are read. */
final readonly class Settings
{
    /** A shorter digest key is refused. */
    public const int MIN_DIGEST_KEY_LENGTH = 32;

    public const int MAX_TIMEOUT_MILLISECONDS = 600_000;

    // Within the longest job deadline the reranking services in use accept.
    public const int MAX_RERANK_TIMEOUT_MILLISECONDS = 300_000;

    /**
     * @param  bool  $storeQueryText  keep the query text itself in the record
     * @param  bool  $queryDigest  keep a keyed digest of the query in the record
     * @param  string|null  $queryDigestKey  the secret the digest is keyed with
     * @param  int  $timeoutMilliseconds  the time budget of one search, for its statements together
     * @param  int  $rerankTimeoutMilliseconds  the time budget of the rerank step, apart from the statements' budget
     */
    public function __construct(
        public string $ranking = 'keyword-en-v1',
        public int $defaultLimit = 10,
        public int $maxQueryLength = 1000,
        public bool $storeQueryText = true,
        public bool $queryDigest = false,
        #[\SensitiveParameter]
        public ?string $queryDigestKey = null,
        public ?string $connection = null,
        public int $timeoutMilliseconds = 5000,
        public int $rerankTimeoutMilliseconds = 5000,
        public int $answerTimeoutMilliseconds = 60_000,
        public bool $storeAnswerText = true,
    ) {
        if ($ranking === '') {
            throw new InvalidConfiguration('retrieval.ranking must name a ranking version.');
        }
        if ($defaultLimit < 1 || $defaultLimit > Retriever::MAX_LIMIT) {
            throw new InvalidConfiguration('retrieval.default_limit must be between 1 and '.Retriever::MAX_LIMIT.'.');
        }
        if ($timeoutMilliseconds < 1 || $timeoutMilliseconds > self::MAX_TIMEOUT_MILLISECONDS) {
            throw new InvalidConfiguration('retrieval.timeout_ms must be between 1 and '.self::MAX_TIMEOUT_MILLISECONDS.'.');
        }
        if ($rerankTimeoutMilliseconds < 1 || $rerankTimeoutMilliseconds > self::MAX_RERANK_TIMEOUT_MILLISECONDS) {
            throw new InvalidConfiguration('retrieval.rerank_timeout_ms must be between 1 and '.self::MAX_RERANK_TIMEOUT_MILLISECONDS.'.');
        }
        if ($answerTimeoutMilliseconds < 1 || $answerTimeoutMilliseconds > self::MAX_TIMEOUT_MILLISECONDS) {
            throw new InvalidConfiguration('retrieval.answer_timeout_ms must be between 1 and '.self::MAX_TIMEOUT_MILLISECONDS.'.');
        }
        if ($maxQueryLength < 1) {
            throw new InvalidConfiguration('retrieval.max_query_length must be at least 1.');
        }
    }

    /**
     * @param  array<array-key, mixed>  $config  the values of config/retrieval.php
     */
    public static function fromArray(#[\SensitiveParameter] array $config): self
    {
        $ranking = $config['ranking'] ?? null;
        $defaultLimit = $config['default_limit'] ?? null;
        $maxQueryLength = $config['max_query_length'] ?? null;
        $storeQueryText = $config['store_query_text'] ?? null;
        $queryDigest = $config['query_digest'] ?? null;
        $queryDigestKey = $config['query_digest_key'] ?? null;
        $connection = $config['connection'] ?? null;
        $timeout = $config['timeout_ms'] ?? null;
        // A config published before reranking existed has no such key, and gets the default.
        $rerankTimeout = $config['rerank_timeout_ms'] ?? 5000;

        $answerTimeout = array_key_exists('answer_timeout_ms', $config) ? $config['answer_timeout_ms'] : 60_000;
        $storeAnswerText = array_key_exists('store_answer_text', $config) ? $config['store_answer_text'] : true;

        if (! is_int($answerTimeout) || ! is_bool($storeAnswerText)) {
            throw new InvalidConfiguration('The answer timeout must be an integer and store_answer_text must be a boolean.');
        }
        if (! is_string($ranking) || ! is_int($defaultLimit) || ! is_int($maxQueryLength) || ! is_bool($storeQueryText) || ! is_bool($queryDigest) || ! is_int($timeout) || ! is_int($rerankTimeout)) {
            throw new InvalidConfiguration('The retrieval configuration is incomplete or has a value of the wrong type.');
        }
        if ($queryDigestKey !== null && ! is_string($queryDigestKey)) {
            throw new InvalidConfiguration('retrieval.query_digest_key must be a string or null.');
        }
        if ($connection !== null && ! is_string($connection)) {
            throw new InvalidConfiguration('retrieval.connection must be a connection name or null.');
        }

        return new self($ranking, $defaultLimit, $maxQueryLength, $storeQueryText, $queryDigest, $queryDigestKey, $connection, $timeout, $rerankTimeout, $answerTimeout, $storeAnswerText);
    }

    /**
     * The key for the query digest, or null when the digest is off. With the digest on and no
     * usable key this throws: an unkeyed digest of a guessable query hides nothing.
     */
    public function digestKey(): ?string
    {
        if (! $this->queryDigest) {
            return null;
        }
        if ($this->queryDigestKey === null || strlen($this->queryDigestKey) < self::MIN_DIGEST_KEY_LENGTH) {
            throw new InvalidConfiguration(
                'retrieval.query_digest is on, so retrieval.query_digest_key must hold a secret of at least '.self::MIN_DIGEST_KEY_LENGTH.' bytes.',
            );
        }

        return $this->queryDigestKey;
    }
}
