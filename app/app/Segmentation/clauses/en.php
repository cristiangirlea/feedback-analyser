<?php

// The clause rules for English. Tuned only on an evaluation's development split.
return [

    // A cut goes before each of these.
    'contrast' => ['but', 'however', 'although', 'though', 'whereas', 'yet'],

    // One of these after the last of several commas makes the clause a list, which commas do not cut.
    'list' => ['and', 'or'],

    // Which punctuation rules apply.
    'semicolon' => true,
    'dash' => true,
    'comma' => true,

];
