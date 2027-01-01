<?php

declare(strict_types=1);

return [
    // Not a setting here: the application's own connection is the one that carries the workspace.
    'connection' => null,

    // Not a setting here: the trigger that fills comments.search_vector is built for this version.
    'ranking' => 'keyword-en-v1',

    // Not settings here: every search names its limit, and the API refuses longer words first.
    'default_limit' => 10,
    'max_query_length' => 1000,

    // The time budget of one search in milliseconds; a search over it fails and writes no record.
    'timeout_ms' => filter_var(env('RETRIEVAL_TIMEOUT_MS', 5000), FILTER_VALIDATE_INT),

    // The time budget of the bridge's rerank step in milliseconds; a later answer fails the search, and writes no record.
    'rerank_timeout_ms' => filter_var(env('RETRIEVAL_RERANK_TIMEOUT_MS', 5000), FILTER_VALIDATE_INT),

    // The local model can take 50 seconds on one attempt, with one shorter prompt allowed after a size refusal.
    'answer_timeout_ms' => 120_000,

    // Off and not a setting: what a person types is stored only once masked, and queries are not masked yet.
    'store_query_text' => false,

    // When true, the record keeps an HMAC-SHA-256 of the query, keyed with the secret below.
    'query_digest' => filter_var(env('RETRIEVAL_QUERY_DIGEST', false), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE),

    // At least 32 bytes; with the digest on and no key here, every search is refused.
    'query_digest_key' => env('RETRIEVAL_QUERY_DIGEST_KEY'),
];
