<?php

declare(strict_types=1);

namespace Citable\Retrieval\Tests;

use Citable\Retrieval\Record\RecordSchema;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

final class RerankRecordSchemaTest extends TestCase
{
    private function connection(): Connection
    {
        $connection = DB::connection();
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function rerankerColumn(): ?array
    {
        $row = DB::selectOne(
            'SELECT data_type, character_maximum_length, is_nullable FROM information_schema.columns'
            .' WHERE table_schema = current_schema() AND table_name = ? AND column_name = ?',
            [RecordSchema::TABLE, RecordSchema::RERANKER],
        );

        if ($row === null) {
            return null;
        }
        self::assertIsObject($row);

        $values = [];
        foreach (get_object_vars($row) as $column => $value) {
            $values[(string) $column] = $value;
        }

        return $values;
    }

    public function test_the_migration_adds_a_nullable_reranker_column(): void
    {
        self::assertSame(['data_type' => 'character varying', 'character_maximum_length' => 255, 'is_nullable' => 'YES'], $this->rerankerColumn());
    }

    public function test_records_written_before_the_column_read_back_with_no_reranker(): void
    {
        $this->note(1, 1, 'the parcel arrived late');
        RecordSchema::dropReranker($this->connection());
        try {
            self::assertNull($this->rerankerColumn());

            // A table not yet migrated still takes a search of another mode.
            $before = $this->search('parcel');
        } finally {
            RecordSchema::addReranker($this->connection());
        }
        $record = $this->record($before->recordId);
        self::assertArrayHasKey('reranker', $record);
        self::assertNull($record['reranker']);
        self::assertSame('keyword', $record['mode']);
    }

    public function test_the_column_cannot_be_changed_once_written(): void
    {
        $this->note(1, 1, 'the parcel arrived late');
        $id = $this->search('parcel')->recordId;

        $this->expectExceptionMessage('search records are immutable');
        DB::table(RecordSchema::TABLE)->where('id', $id)->update(['reranker' => 'changed@1']);
    }
}
