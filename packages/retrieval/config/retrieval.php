<?php

declare(strict_types=1);

return [
    // The database connection for searches and their records; null is the default connection.
    'connection' => env('RETRIEVAL_CONNECTION'),

    // The ranking version a search uses when the request names none.
    'ranking' => env('RETRIEVAL_RANKING', 'keyword-en-v1'),

    // Results per search when the request names no limit; the hard maximum is fixed in code.
    'default_limit' => filter_var(env('RETRIEVAL_DEFAULT_LIMIT', 10), FILTER_VALIDATE_INT),

    // A longer query is refused before any query runs.
    'max_query_length' => filter_var(env('RETRIEVAL_MAX_QUERY_LENGTH', 1000), FILTER_VALIDATE_INT),

    // The time budget of one search in milliseconds; a search over it fails and writes no record.
    'timeout_ms' => filter_var(env('RETRIEVAL_TIMEOUT_MS', 5000), FILTER_VALIDATE_INT),

    // The time budget of the rerank step in milliseconds (1 to 300000), passed to the reranker; a later answer fails the search.
    'rerank_timeout_ms' => filter_var(env('RETRIEVAL_RERANK_TIMEOUT_MS', 5000), FILTER_VALIDATE_INT),

    // The writer has a separate time budget from the database statements.
    'answer_timeout_ms' => filter_var(env('RETRIEVAL_ANSWER_TIMEOUT_MS', 60000), FILTER_VALIDATE_INT),

    // Switch off to keep only the keys of each claim's citations.
    'store_answer_text' => filter_var(env('RETRIEVAL_STORE_ANSWER_TEXT', true), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE),

    // When true, the record keeps the query text itself.
    'store_query_text' => filter_var(env('RETRIEVAL_STORE_QUERY_TEXT', true), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE),

    // When true, the record keeps an HMAC-SHA-256 of the query, keyed with the secret below.
    'query_digest' => filter_var(env('RETRIEVAL_QUERY_DIGEST', false), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE),

    // At least 32 bytes; with the digest on and no key here, every search is refused.
    'query_digest_key' => env('RETRIEVAL_QUERY_DIGEST_KEY'),
];
