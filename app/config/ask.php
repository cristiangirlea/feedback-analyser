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

    // The lower edges of medium and high confidence, from the same questions; null where the bands did not hold.
    'bands' => [
        'keyword' => null,
        'vector' => [0.6124526176700716, 0.6645182561498111],
        'fused' => null,
        'fused_rerank' => [0.41002848744392395, 4.370730876922607],
    ],

    // vector: the comments nearest the question; fused: keywords and vectors merged. Held-out results chose vector.
    'search' => env('ASK_SEARCH', 'vector'),

    // In a fused search only: rerank the candidates through the bridge and keep the best by its score.
    'rerank' => filter_var(env('ASK_RERANK', true), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE),

];
