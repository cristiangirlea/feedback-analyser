<?php

declare(strict_types=1);

namespace Citable\Retrieval\Record;

use Illuminate\Database\ConnectionResolverInterface;

/** Writes each record as one row of the package's own table. */
final readonly class DatabaseSearchRecorder implements SearchRecorder
{
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ?string $connection = null,
    ) {}

    public function record(SearchRecord $record): void
    {
        $row = [
            'id' => $record->id,
            'searched_at' => $record->searchedAt->format('Y-m-d\TH:i:s.uP'),
            'corpus' => $record->corpus,
            'mode' => $record->mode->value,
            'ranking_version' => $record->rankingVersion,
            'scope_column' => $record->scopeColumn,
            'scope_value' => $record->scopeValue,
            'scope' => self::json($record->scope),
            'query_digest' => $record->queryDigest,
            'query_text' => $record->queryText,
            'result_limit' => $record->limit,
            'results' => self::json($record->results()),
            'result_count' => count($record->hits),
            'floor_refused' => $record->floorRefused ? 'true' : 'false',
            'duration_us' => $record->durationMicroseconds,
        ];
        // Only when a reranker ran, so a table not yet migrated for it still takes the other modes.
        if ($record->reranker !== null) {
            $row['reranker'] = $record->reranker;
        }

        $this->connections->connection($this->connection)->table(RecordSchema::TABLE)->insert($row);
    }

    /**
     * @param  array<array-key, mixed>  $value
     */
    private static function json(array $value): string
    {
        // Every float is written so that it reads back as itself, whatever precision the host set.
        $precision = ini_set('serialize_precision', '-1');
        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        } finally {
            if ($precision !== false) {
                ini_set('serialize_precision', $precision);
            }
        }
    }
}
