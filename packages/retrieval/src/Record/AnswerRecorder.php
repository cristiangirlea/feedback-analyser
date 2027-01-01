<?php

declare(strict_types=1);

namespace Citable\Retrieval\Record;

interface AnswerRecorder
{
    /** A failure must throw so that no answer leaves unrecorded, and its exception must hold no text of the record. */
    public function record(#[\SensitiveParameter] AnswerRecord $record): void;
}
