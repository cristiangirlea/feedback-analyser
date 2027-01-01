<?php

// Ask: how the comments behind an answer are found.
return [

    // Tuned on the development questions for the pinned embedding model and reranker.
    'thresholds' => [
        'keyword' => null,
        'vector' => 0.5441663484278704,
        'fused' => 0.5441663484278704,
        'fused_rerank' => -3.347517967224121,
    ],

    // The lower edges of medium and high confidence, once measured.
    'bands' => [
        'keyword' => null,
        'vector' => null,
        'fused' => null,
        'fused_rerank' => null,
    ],

    // vector: the comments nearest the question; fused: keywords and vectors merged. Held-out results chose vector.
    'search' => env('ASK_SEARCH', 'vector'),

    // In a fused search only: rerank the candidates through the bridge and keep the best by its score.
    'rerank' => filter_var(env('ASK_RERANK', true), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE),

];
