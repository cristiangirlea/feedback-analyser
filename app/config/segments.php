<?php

// How a comment is cut into segments. The clause rules themselves are one file per language in app/Segmentation/clauses.
return [

    // Off: a segment is a whole sentence. On: the clause rules cut sentences further.
    'clauses' => filter_var(env('SEGMENT_CLAUSES', true), FILTER_VALIDATE_BOOL),

    // The language of a comment that names none. One without a rule file is cut into sentences only.
    'default_language' => (string) env('SEGMENT_DEFAULT_LANGUAGE', 'en'),

];
