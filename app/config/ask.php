<?php

// Ask: how the comments behind an answer are found.
return [

    // Rerank the fused candidates through the bridge and keep the best by its score; off keeps the fused list's best.
    'rerank' => filter_var(env('ASK_RERANK', true), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE),

];
