<?php

namespace App\Masking;

/**
 * One row as the Masker is given it: its comment, its extra texts by name, the key that names it
 * at the bridge, the identity of the model files, and its saved submissions.
 */
final readonly class MaskRow
{
    /**
     * @param  array<string, string>  $extras  short texts stored beside the comment, by name
     * @param  string  $key  printable ASCII naming this row, the same on every run
     * @param  string  $model  the identity of the model files the bridge loads, as the app reads it before it submits
     */
    public function __construct(
        public string $text,
        public array $extras,
        public string $key,
        public string $model,
        public Submissions $submissions,
    ) {}
}
