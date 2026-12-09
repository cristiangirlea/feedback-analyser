<?php

declare(strict_types=1);

namespace Citable\Retrieval\Tests;

use Citable\Retrieval\Hit;
use Citable\Retrieval\Internal\FusedSearch;
use Citable\Retrieval\ListRank;
use Citable\Retrieval\Mode;
use Citable\Retrieval\Outcome;
use Citable\Retrieval\QueryVector;
use Citable\Retrieval\Ranking\FusionVersion;
use Citable\Retrieval\Ranking\VectorRankingVersion;
use Citable\Retrieval\Scope;
use Citable\Retrieval\SearchRequest;
use Citable\Retrieval\Tests\Fixtures\NotesCorpus;
use Citable\Retrieval\Tests\Fixtures\VectorNotesCorpus;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

final class FusedSearchTest extends VectorTestCase
{
    /**
     * Keyword list for "parcel": 1 (in the title), 2 (short body), 4 (long body).
     * Vector list for [1, 0, 0]: 2 (same direction), 3 (close), 1 (at a right angle).
     */
    private function fixture(): void
    {
        $this->vnote(1, 1, [0, 1, 0], 'about a delivery', title: 'parcel');
        $this->vnote(2, 1, [1, 0, 0], 'parcel arrived');
        $this->vnote(3, 1, [0.9, 0.1, 0], 'the box was late');
        $this->vnote(4, 1, null, 'the parcel arrived four days late and nobody told us about the delay at all');
    }

    /**
     * @return array<string, array{int, float}>
     */
    private static function ranks(Hit $hit): array
    {
        return array_map(static fn (ListRank $list): array => [$list->rank, $list->score], $hit->lists);
    }

    public function test_the_lists_are_what_the_fixture_says(): void
    {
        $this->fixture();

        self::assertSame([1, 2, 4], $this->search('parcel', ranking: self::KEYWORD)->keys());
        self::assertSame([2, 3, 1], $this->vectorSearch([1, 0, 0])->keys());
    }

    public function test_the_fused_score_is_the_sum_of_reciprocal_ranks(): void
    {
        $this->fixture();
        $keyword = $this->search('parcel', ranking: self::KEYWORD)->hits;
        $vector = $this->vectorSearch([1, 0, 0])->hits;

        $result = $this->fusedSearch('parcel', [1, 0, 0]);

        self::assertSame(Mode::Fused, $result->mode);
        self::assertSame(self::FUSED, $result->rankingVersion);
        self::assertSame(Outcome::Hits, $result->outcome);
        self::assertSame([2, 1, 3, 4], $result->keys());
        self::assertSame([
            1.0 / (60 + 2) + 1.0 / (60 + 1),
            1.0 / (60 + 1) + 1.0 / (60 + 3),
            1.0 / (60 + 2),
            1.0 / (60 + 3),
        ], array_map(static fn (Hit $hit): float => $hit->score, $result->hits));

        self::assertSame(['keyword' => [2, $keyword[1]->score], 'vector' => [1, $vector[0]->score]], self::ranks($result->hits[0]));
        self::assertSame(['keyword' => [1, $keyword[0]->score], 'vector' => [3, $vector[2]->score]], self::ranks($result->hits[1]));
        self::assertSame(['vector' => [2, $vector[1]->score]], self::ranks($result->hits[2]));
        self::assertSame(['keyword' => [3, $keyword[2]->score]], self::ranks($result->hits[3]));
        // The keyword list's excerpt where it found the row, the start of the text where only the vector did.
        self::assertSame($keyword[1]->excerpt, $result->hits[0]->excerpt);
        self::assertSame('the box was late', $result->hits[2]->excerpt);
    }

    public function test_equal_fused_scores_are_ordered_by_key(): void
    {
        // 6 is first by keyword and second by vector, 5 the other way round: the sums are equal.
        $this->vnote(6, 1, [0.9, 0.1, 0], 'about a delivery', title: 'parcel');
        $this->vnote(5, 1, [1, 0, 0], 'parcel arrived');
        self::assertSame([6, 5], $this->search('parcel', ranking: self::KEYWORD)->keys());
        self::assertSame([5, 6], $this->vectorSearch([1, 0, 0])->keys());

        $result = $this->fusedSearch('parcel', [1, 0, 0]);

        self::assertSame($result->hits[0]->score, $result->hits[1]->score);
        self::assertSame([5, 6], $result->keys());
    }

    public function test_k_and_the_candidates_of_each_list_come_from_the_version(): void
    {
        $this->fixture();
        $this->registry()->register(new FusionVersion('fused-k1-two', self::KEYWORD, self::VECTOR, k: 1, candidates: 2));

        $result = $this->fusedSearch('parcel', [1, 0, 0], ranking: 'fused-k1-two');

        // Row 4 is third by keyword and row 1 third by vector, so neither of those ranks counts.
        self::assertSame([2, 1, 3], $result->keys());
        self::assertSame([1.0 / (1 + 2) + 1.0 / (1 + 1), 1.0 / (1 + 1), 1.0 / (1 + 2)], array_map(static fn (Hit $hit): float => $hit->score, $result->hits));
        self::assertSame(['keyword'], array_keys($result->hits[1]->lists));
    }

    public function test_the_statement_itself_returns_no_more_candidates_per_list_than_the_version_allows(): void
    {
        // Three rows in each list, one more than the version below allows.
        $this->fixture();
        $this->registry()->register(new FusionVersion('fused-two', self::KEYWORD, self::VECTOR, candidates: 2));

        self::assertSame(['keyword' => 3, 'vector' => 3], $this->rowsPerList(self::FUSED));
        self::assertSame(['keyword' => 2, 'vector' => 2], $this->rowsPerList('fused-two'));
    }

    /**
     * The rows the fused statement returns for each list, counted by running it again.
     *
     * @return array<string, int>
     */
    private function rowsPerList(string $ranking): array
    {
        $statements = [];
        DB::listen(static function (QueryExecuted $query) use (&$statements): void {
            if (str_contains($query->sql, '<=>') && str_contains($query->sql, 'ts_rank')) {
                $statements[] = [$query->sql, $query->bindings];
            }
        });
        $this->fusedSearch('parcel', [1, 0, 0], ranking: $ranking);
        self::assertCount(1, $statements);

        $counts = [];
        foreach (DB::select("SELECT list, count(*) AS n FROM ({$statements[0][0]}) AS fused GROUP BY list ORDER BY list", $statements[0][1]) as $row) {
            $values = (array) $row;
            self::assertIsString($values['list']);
            self::assertIsInt($values['n']);
            $counts[$values['list']] = $values['n'];
        }

        return $counts;
    }

    public function test_each_list_is_cut_by_its_own_floor_before_fusion(): void
    {
        $this->fixture();
        // Row 1 lies at a right angle to the query: similarity 0, under this floor.
        $this->registry()->register(new VectorRankingVersion('vector-half', self::MODEL, 3, 0.5));
        $this->registry()->register(new FusionVersion('fused-half', self::KEYWORD, 'vector-half'));
        $this->variant('keyword-high', scoreFloor: $this->search('parcel', ranking: self::KEYWORD)->hits[1]->score);
        $this->registry()->register(new FusionVersion('fused-high', 'keyword-high', self::VECTOR));

        $half = $this->fusedSearch('parcel', [1, 0, 0], ranking: 'fused-half');
        self::assertSame(['keyword'], array_keys($half->hits[1]->lists));
        self::assertSame(1, $half->hits[1]->key);

        $high = $this->fusedSearch('parcel', [1, 0, 0], ranking: 'fused-high');
        self::assertSame([2, 1, 3], $high->keys());
        self::assertSame(['keyword' => [2, $high->hits[0]->lists['keyword']->score], 'vector' => [1, 1.0]], self::ranks($high->hits[0]));
    }

    public function test_a_query_with_no_words_left_still_returns_the_vector_ranks_and_says_so(): void
    {
        $this->fixture();

        foreach (['', 'the and it was'] as $query) {
            $result = $this->fusedSearch($query, [1, 0, 0]);

            self::assertSame(Outcome::EmptyQueryVectorHits, $result->outcome, $query);
            self::assertSame([2, 3, 1], $result->keys());
            self::assertSame([1.0 / 61, 1.0 / 62, 1.0 / 63], array_map(static fn (Hit $hit): float => $hit->score, $result->hits));
            self::assertSame(['vector'], array_keys($result->hits[0]->lists));
            self::assertFalse($result->floorRefused());
        }
    }

    public function test_words_the_scope_finds_too_common_also_leave_the_vector_ranks(): void
    {
        for ($id = 1; $id <= 30; $id++) {
            $this->vnote($id, 1, [1, $id * 0.01, 0], 'parcel note');
        }

        $result = $this->fusedSearch('parcel', [1, 0, 0], limit: 3);

        self::assertSame(Outcome::EmptyQueryVectorHits, $result->outcome);
        self::assertSame([1, 2, 3], $result->keys());
    }

    public function test_the_outcomes_when_nothing_is_returned(): void
    {
        $this->vnote(1, 1, null, 'parcel');
        $this->registry()->register(new VectorRankingVersion('vector-strict', self::MODEL, 3, 0.99));
        $this->variant('keyword-strict', scoreFloor: 100.0);
        $this->registry()->register(new FusionVersion('fused-strict', 'keyword-strict', 'vector-strict'));

        self::assertSame(Outcome::NoMatch, $this->fusedSearch('submarine', [1, 0, 0])->outcome);
        self::assertSame(Outcome::EmptyQuery, $this->fusedSearch('the', [1, 0, 0])->outcome);

        $keywordFloor = $this->fusedSearch('parcel', [1, 0, 0], ranking: 'fused-strict');
        self::assertSame(Outcome::BelowFloor, $keywordFloor->outcome);
        self::assertTrue($keywordFloor->floorRefused());

        $this->vnote(2, 1, [0, 1, 0], 'box');
        $vectorFloor = $this->fusedSearch('submarine', [1, 0, 0], ranking: 'fused-strict');
        self::assertSame(Outcome::BelowFloor, $vectorFloor->outcome);
        self::assertSame([], $vectorFloor->keys());

        // A floor that refused rows says more than words that were all dropped.
        self::assertSame(Outcome::BelowFloor, $this->fusedSearch('the', [1, 0, 0], ranking: 'fused-strict')->outcome);
    }

    public function test_both_lists_are_read_in_one_statement(): void
    {
        $this->fixture();
        $statements = [];
        DB::listen(static function (QueryExecuted $query) use (&$statements): void {
            if (str_contains($query->sql, '<=>') || str_contains($query->sql, 'ts_rank')) {
                $statements[] = $query->sql;
            }
        });

        $this->fusedSearch('parcel', [1, 0, 0]);

        self::assertCount(1, $statements);
        self::assertStringContainsString('<=>', $statements[0]);
        self::assertStringContainsString('ts_rank', $statements[0]);
    }

    public function test_a_corpus_table_named_like_a_list_of_the_statement_is_searched(): void
    {
        $this->fixture();

        foreach (['keyword_list', 'vector_list', 'keyword_rows', 'vector_rows'] as $table) {
            DB::unprepared("ALTER TABLE notes RENAME TO {$table}");
            try {
                $result = $this->retriever()->search(new VectorNotesCorpus(notes: new NotesCorpus(table: $table)), new SearchRequest(
                    'parcel', Scope::where('tenant_id', 1), mode: Mode::Fused, ranking: self::FUSED, vector: new QueryVector([1, 0, 0], self::MODEL),
                ));
            } finally {
                DB::unprepared("ALTER TABLE {$table} RENAME TO notes");
            }

            self::assertSame([2, 1, 3, 4], $result->keys(), $table);
        }
    }

    public function test_equal_sums_whose_doubles_differ_are_ordered_by_key(): void
    {
        // 1 / (60 + 12) + 1 / (60 + 28) and 1 / (60 + 6) + 1 / (60 + 39) are both 5 / 198.
        $keyword = [...self::filler('k', 5), new Hit(2, 0.0, ''), ...self::filler('kk', 5), new Hit(1, 0.0, '')];
        $vector = [...self::filler('v', 27), new Hit(1, 0.0, ''), ...self::filler('vv', 10), new Hit(2, 0.0, '')];
        self::assertSame([6, 12], [self::rankOf(2, $keyword), self::rankOf(1, $keyword)]);
        self::assertSame([28, 39], [self::rankOf(1, $vector), self::rankOf(2, $vector)]);

        $hits = FusedSearch::fuse(new FusionVersion('fused-unit', self::KEYWORD, self::VECTOR), ['keyword' => $keyword, 'vector' => $vector], 2);

        self::assertSame([1, 2], array_map(static fn (Hit $hit): int|string => $hit->key, $hits));
        // The scores stay the doubles of the sums, which differ in the last bit.
        self::assertSame([1.0 / 72 + 1.0 / 88, 1.0 / 66 + 1.0 / 99], array_map(static fn (Hit $hit): float => $hit->score, $hits));
        self::assertLessThan($hits[1]->score, $hits[0]->score);
    }

    /**
     * Hits with text keys of their own, which no other list shares.
     *
     * @return list<Hit>
     */
    private static function filler(string $list, int $count): array
    {
        return array_map(static fn (int $i): Hit => new Hit("{$list}-{$i}", 0.0, ''), range(1, $count));
    }

    /**
     * @param  list<Hit>  $hits
     */
    private static function rankOf(int $key, array $hits): int
    {
        foreach ($hits as $position => $hit) {
            if ($hit->key === $key) {
                return $position + 1;
            }
        }
        self::fail("Key {$key} is not in the list.");
    }

    public function test_only_a_fused_hit_carries_its_list_ranks_in_json(): void
    {
        $this->fixture();

        $keyword = $this->search('parcel', ranking: self::KEYWORD)->hits[0];
        // The shape a keyword hit has always had: key, score and excerpt, nothing else.
        self::assertSame(
            json_encode(['key' => $keyword->key, 'score' => $keyword->score, 'excerpt' => $keyword->excerpt], JSON_THROW_ON_ERROR),
            json_encode($keyword, JSON_THROW_ON_ERROR),
        );
        self::assertSame(['key', 'score', 'excerpt'], array_keys(self::decoded($this->vectorSearch([1, 0, 0])->hits[0])));

        $fused = self::decoded($this->fusedSearch('parcel', [1, 0, 0])->hits[0]);
        self::assertSame(['key', 'score', 'excerpt', 'lists'], array_keys($fused));
        self::assertIsArray($fused['lists']);
        self::assertSame(['keyword', 'vector'], array_keys($fused['lists']));
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function decoded(Hit $hit): array
    {
        $decoded = json_decode(json_encode($hit, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    public function test_a_text_key_ties_and_merges_by_its_exact_value(): void
    {
        $fusion = new FusionVersion('fused-unit', self::KEYWORD, self::VECTOR);

        $hits = FusedSearch::fuse($fusion, [
            'keyword' => [new Hit('b', 0.5, ''), new Hit('a', 0.4, ''), new Hit('1', 0.3, '')],
            'vector' => [new Hit('a', 0.9, ''), new Hit('b', 0.8, ''), new Hit(1, 0.7, '')],
        ], 10);

        self::assertSame(['a', 'b', '1', 1], array_map(static fn (Hit $hit): int|string => $hit->key, $hits));
        self::assertSame($hits[0]->score, $hits[1]->score);
        self::assertSame($hits[2]->score, $hits[3]->score);
    }
}
