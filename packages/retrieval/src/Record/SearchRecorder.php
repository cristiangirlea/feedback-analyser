<?php

declare(strict_types=1);

namespace Citable\Retrieval\Record;

/** Where search records go. It can add a record and nothing else. */
interface SearchRecorder
{
    /** Stores the record under its own id; a failure must throw, so no result leaves unrecorded. */
    public function record(SearchRecord $record): void;
}
