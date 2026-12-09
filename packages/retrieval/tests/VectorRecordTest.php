<?php

declare(strict_types=1);

namespace Citable\Retrieval\Tests;

use Citable\Retrieval\Hit;
use Citable\Retrieval\Ranking\VectorRankingVersion;
use Citable\Retrieval\Settings;

final class VectorRecordTest extends VectorTestCase
{
    private const string KEY = 'a-test-key-of-at-least-32-bytes-long';

    // Distinct digits, so a stored copy of the query vector would show.
    private const array QUERY = [0.8125, 0.4375, 0.0625];

    /**
     * @return array<array-key, mixed>
     */
    private static function decoded(mixed $value): array
    {
        self::assertIsString($value);
        $decoded = json_decode($value, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    // jsonb stores object keys in an order of its own.
    private static function keySorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::keySorted(...), $value);
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private static function assertNoVectorStored(array $record): void
    {
        // The id, the time and the duration are random or clock digits, so they are left out.
        unset($record['id'], $record['searched_at'], $record['duration_us']);
        $stored = json_encode($record, JSON_THROW_ON_ERROR);
        foreach (['8125', '4375', '0625'] as $digits) {
            self::assertStringNotContainsString($digits, $stored);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->vnote(1, 1, [1, 0, 0], 'parcel arrived');
        $this->vnote(2, 1, [0, 1, 0], 'about a delivery', title: 'parcel');
        // Text and digest are both on: a vector search still keeps neither, as it has no words.
        $this->retrieverWith(new Settings(storeQueryText: true, queryDigest: true, queryDigestKey: self::KEY));
    }

    public function test_a_vector_search_is_recorded_with_its_version_and_no_query(): void
    {
        $result = $this->vectorSearch(self::QUERY, limit: 5);
        $record = $this->record($result->recordId);

        self::assertSame(1, $this->recordCount());
        self::assertSame('vector', $record['mode']);
        self::assertSame(self::VECTOR, $record['ranking_version']);
        self::assertNull($record['query_text']);
        self::assertNull($record['query_digest']);
        self::assertSame(5, $record['result_limit']);
        self::assertSame(2, $record['result_count']);
        self::assertFalse($record['floor_refused']);
        self::assertSame(
            array_map(static fn (Hit $hit): array => ['key' => $hit->key, 'score' => $hit->score], $result->hits),
            self::decoded($record['results']),
        );
        self::assertNoVectorStored($record);
    }

    public function test_a_fused_search_is_recorded_with_each_lists_rank_and_score(): void
    {
        $result = $this->fusedSearch('parcel', self::QUERY);
        $record = $this->record($result->recordId);

        self::assertSame('fused', $record['mode']);
        self::assertSame(self::FUSED, $record['ranking_version']);
        self::assertSame('parcel', $record['query_text']);
        self::assertSame(hash_hmac('sha256', 'parcel', self::KEY), $record['query_digest']);

        $expected = array_map(static fn (Hit $hit): array => [
            'key' => $hit->key,
            'score' => $hit->score,
            'lists' => array_map(static fn ($list): array => ['rank' => $list->rank, 'score' => $list->score], $hit->lists),
        ], $result->hits);
        self::assertSame(self::keySorted($expected), self::keySorted(self::decoded($record['results'])));
        self::assertSame(['keyword', 'vector'], array_keys($expected[0]['lists']));
        self::assertNoVectorStored($record);
    }

    public function test_a_vector_search_the_floor_refused_is_recorded_as_such(): void
    {
        $this->registry()->register(new VectorRankingVersion('vector-strict', self::MODEL, 3, 0.999));

        $result = $this->vectorSearch([0, 0, 1], ranking: 'vector-strict');
        $record = $this->record($result->recordId);

        self::assertTrue($record['floor_refused']);
        self::assertSame(0, $record['result_count']);
        self::assertSame([], self::decoded($record['results']));
    }

    public function test_a_keyword_search_keeps_its_record_shape(): void
    {
        $result = $this->search('parcel');

        $results = self::decoded($this->record($result->recordId)['results']);
        self::assertNotSame([], $results);
        foreach ($results as $row) {
            self::assertIsArray($row);
            self::assertSame(['key', 'score'], array_keys($row));
        }
    }
}
