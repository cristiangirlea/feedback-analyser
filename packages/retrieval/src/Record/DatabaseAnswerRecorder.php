<?php

declare(strict_types=1);

namespace Citable\Retrieval\Record;

use Citable\Retrieval\Internal\Text;
use Illuminate\Database\ConnectionResolverInterface;

final readonly class DatabaseAnswerRecorder implements AnswerRecorder
{
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ?string $connection = null,
    ) {}

    public function record(#[\SensitiveParameter] AnswerRecord $record): void
    {
        $this->connections->connection($this->connection)->table(RecordSchema::ANSWERS)->insert([
            'id' => $record->id,
            'answered_at' => $record->answeredAt->format('Y-m-d\TH:i:s.uP'),
            'search_id' => $record->searchId,
            'corpus' => $record->corpus,
            'scope_column' => $record->scopeColumn,
            'scope_value' => $record->scopeValue,
            'mode' => $record->mode->value,
            'deciding_score' => $record->decidingScore === null ? null : Text::double($record->decidingScore),
            'threshold' => $record->threshold === null ? null : Text::double($record->threshold),
            'outcome' => $record->outcome->value,
            'writer' => $record->writer,
            'claims' => json_encode($record->claims, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'dropped_counts' => json_encode((object) $record->droppedCounts, JSON_THROW_ON_ERROR),
            'writer_duration_us' => $record->writerDurationMicroseconds,
        ]);
    }
}
