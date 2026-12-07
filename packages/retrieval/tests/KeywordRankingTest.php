<?php

declare(strict_types=1);

namespace Citable\Retrieval\Tests;

use Citable\Retrieval\Mode;
use Citable\Retrieval\Outcome;
use Citable\Retrieval\Ranking\QuerySyntax;
use Citable\Retrieval\Ranking\ShippedRankings;
use Illuminate\Support\Facades\DB;

final class KeywordRankingTest extends TestCase
{
    public function test_results_come_best_first_with_score_and_excerpt(): void
    {
        $this->note(1, 1, 'The office moved to a new floor last spring and the kitchen is bigger now.');
        $this->note(2, 1, 'The parcel was late. Another parcel never came, and the parcel office was closed.');
        $this->note(3, 1, 'One parcel arrived on a rainy Tuesday along with a long list of other unrelated things for the team.');

        $result = $this->search('parcel');

        self::assertSame([2, 3], $result->keys());
        self::assertSame(Outcome::Hits, $result->outcome);
        self::assertSame(Mode::Keyword, $result->mode);
        self::assertSame(ShippedRankings::KEYWORD_ENGLISH_V1, $result->rankingVersion);
        self::assertGreaterThan($result->hits[1]->score, $result->hits[0]->score);
        self::assertStringContainsString('parcel', $result->hits[0]->excerpt);
        // An excerpt is the stored text itself, with no highlight markers added.
        self::assertStringContainsString($result->hits[0]->excerpt, 'The parcel was late. Another parcel never came, and the parcel office was closed.');
        self::assertFalse($result->isEmpty());
        self::assertFalse($result->floorRefused());
    }

    public function test_equal_scores_are_ordered_by_key(): void
    {
        foreach ([7, 3, 9, 1] as $id) {
            $this->note($id, 1, 'the parcel arrived late');
        }

        $result = $this->search('parcel');

        self::assertSame([1, 3, 7, 9], $result->keys());
        self::assertCount(1, array_unique(array_map(static fn ($hit): float => $hit->score, $result->hits)));
    }

    public function test_a_heavier_field_outranks_a_lighter_one(): void
    {
        $this->note(1, 1, 'the parcel arrived late', title: 'weekly summary');
        $this->note(2, 1, 'weekly summary of the week', title: 'parcel');

        self::assertSame([2, 1], $this->search('parcel')->keys());
    }

    public function test_word_forms_match_under_the_english_configuration(): void
    {
        $this->note(1, 1, 'Deliveries were delayed again');

        self::assertSame([1], $this->search('delivery delay')->keys());
    }

    public function test_any_word_may_match_and_a_rarer_word_counts_for_more(): void
    {
        $this->note(1, 1, 'the invoice shows a refund');
        $this->note(2, 1, 'the invoice is correct');
        $this->note(3, 1, 'the invoice came twice');
        $this->note(4, 1, 'the weather was fine');

        $result = $this->search('refund invoice');

        self::assertSame([1, 2, 3], $result->keys());
        self::assertGreaterThan(
            $this->search('invoice')->hits[0]->score,
            $this->search('refund')->hits[0]->score,
        );
    }

    public function test_a_score_at_the_floor_is_returned_and_one_just_below_is_not(): void
    {
        $this->note(1, 1, 'the parcel arrived late');
        $score = $this->search('parcel')->hits[0]->score;
        self::assertGreaterThan(0.0, $score);
        $above = $score * (1 + 2 * PHP_FLOAT_EPSILON);
        self::assertGreaterThan($score, $above);

        $this->variant('floor-at', scoreFloor: $score);
        $this->variant('floor-above', scoreFloor: $above);

        $at = $this->search('parcel', ranking: 'floor-at');
        self::assertSame([1], $at->keys());
        self::assertSame($score, $at->hits[0]->score);
        self::assertSame(Outcome::Hits, $at->outcome);

        $below = $this->search('parcel', ranking: 'floor-above');
        self::assertSame([], $below->keys());
        self::assertSame(Outcome::BelowFloor, $below->outcome);
        self::assertTrue($below->floorRefused());
        self::assertTrue($below->isEmpty());
    }

    public function test_the_floor_is_decided_on_the_exact_score_of_a_multi_term_hit(): void
    {
        $this->note(1, 1, 'the late parcel came with a refund and an invoice');
        $this->note(2, 1, 'the parcel arrived');
        $this->note(3, 1, 'a refund was late');
        $this->note(4, 1, 'an invoice');
        $this->note(5, 1, 'the weather was fine');
        $query = 'late parcel refund invoice';
        $score = $this->search($query)->hits[0]->score;
        $this->variant('floor-at-sum', scoreFloor: $score);
        $this->variant('floor-over-sum', scoreFloor: $score * (1 + 2 * PHP_FLOAT_EPSILON));

        // The session now prints doubles with almost no digits; neither the decision nor the score may follow.
        DB::statement('SET extra_float_digits = -15');
        try {
            $at = $this->search($query, ranking: 'floor-at-sum');
            $over = $this->search($query, ranking: 'floor-over-sum');
        } finally {
            DB::statement('RESET extra_float_digits');
        }

        self::assertSame([1], $at->keys());
        self::assertSame(bin2hex(pack('E', $score)), bin2hex(pack('E', $at->hits[0]->score)));
        $recorded = $this->record($at->recordId)['results'];
        self::assertIsString($recorded);
        self::assertSame([['key' => 1, 'score' => $score]], json_decode($recorded, true));
        self::assertSame([], $over->keys());
        self::assertSame(Outcome::BelowFloor, $over->outcome);
    }

    public function test_a_score_is_the_same_on_every_run(): void
    {
        $this->note(1, 1, 'the late parcel came with a refund and an invoice');
        $this->note(2, 1, 'the parcel arrived');
        $this->note(3, 1, 'a refund was late');

        $scores = [];
        foreach (['late parcel refund invoice', 'invoice refund parcel late', 'refund late invoice parcel'] as $query) {
            $scores[] = bin2hex(pack('E', $this->search($query)->hits[0]->score));
        }

        // Bit for bit: a difference in the last place counts.
        self::assertSame([$scores[0], $scores[0], $scores[0]], $scores);
    }

    public function test_punctuation_separates_words_and_never_requires_both(): void
    {
        $this->note(1, 1, 'the parcel arrived late');
        $this->note(2, 1, 'the refund came');

        foreach (['parcel refund', 'parcel,refund', 'parcel/refund', 'parcel-refund', 'parcel.refund', 'parcel&refund', 'parcel:refund'] as $query) {
            self::assertSame([2, 1], $this->search($query)->keys(), $query);
        }
    }

    public function test_the_term_limit_counts_words_however_they_are_joined(): void
    {
        $this->note(1, 1, 'the parcel arrived late');
        $this->variant('two-joined', maxTerms: 2);

        self::assertSame([], $this->search('submarine,balloon,parcel', ranking: 'two-joined')->keys());
        self::assertSame([1], $this->search('submarine,parcel,balloon', ranking: 'two-joined')->keys());
    }

    public function test_the_floor_keeps_the_rows_at_or_above_it_and_drops_the_rest(): void
    {
        $this->note(1, 1, 'parcel', title: 'parcel');
        $this->note(2, 1, 'the parcel arrived late');
        $all = $this->search('parcel');
        self::assertSame([1, 2], $all->keys());

        $this->variant('floor-between', scoreFloor: $all->hits[0]->score);

        $result = $this->search('parcel', ranking: 'floor-between');
        self::assertSame([1], $result->keys());
        self::assertSame(Outcome::Hits, $result->outcome);
    }

    public function test_a_query_of_stop_words_returns_nothing_and_says_so(): void
    {
        $this->note(1, 1, 'the parcel arrived late and it was the wrong one');

        $result = $this->search('the and it was');

        self::assertSame([], $result->keys());
        self::assertSame(Outcome::EmptyQuery, $result->outcome);
        self::assertFalse($result->floorRefused());
    }

    public function test_an_empty_or_blank_query_returns_nothing_and_says_so(): void
    {
        $this->note(1, 1, 'the parcel arrived late');

        foreach (['', '   ', "\t\n", '!!! ???', "\u{00A0}\u{2003}"] as $query) {
            $result = $this->search($query);
            self::assertSame([], $result->keys());
            self::assertSame(Outcome::EmptyQuery, $result->outcome);
        }
    }

    public function test_a_query_that_matches_nothing_says_so(): void
    {
        $this->note(1, 1, 'the parcel arrived late');

        $result = $this->search('submarine');

        self::assertSame([], $result->keys());
        self::assertSame(Outcome::NoMatch, $result->outcome);
        self::assertFalse($result->floorRefused());
    }

    public function test_a_very_common_term_is_dropped(): void
    {
        for ($id = 1; $id <= 30; $id++) {
            $this->note($id, 1, $id <= 20 ? 'the product is fine' : 'the weather is fine');
        }
        $this->note(31, 1, 'the product refund took weeks');

        $commonOnly = $this->search('product');
        self::assertSame([], $commonOnly->keys());
        self::assertSame(Outcome::EmptyQuery, $commonOnly->outcome);

        self::assertSame([31], $this->search('product refund')->keys());

        $mixed = $this->search('product submarine');
        self::assertSame([], $mixed->keys());
        self::assertSame(Outcome::NoMatch, $mixed->outcome);
    }

    public function test_a_small_scope_drops_no_term_as_common(): void
    {
        for ($id = 1; $id <= 24; $id++) {
            $this->note($id, 1, 'the product is fine');
        }
        $this->variant('no-floor', scoreFloor: 0.0);

        self::assertCount(10, $this->search('product', ranking: 'no-floor')->keys());
        self::assertSame(Outcome::BelowFloor, $this->search('product')->outcome);
    }

    public function test_the_common_term_share_is_counted_inside_the_scope(): void
    {
        for ($id = 1; $id <= 30; $id++) {
            $this->note($id, 1, 'the product is fine');
            $this->note(100 + $id, 2, $id === 1 ? 'the product is fine' : 'the weather is fine');
        }

        self::assertSame(Outcome::EmptyQuery, $this->search('product', tenant: 1)->outcome);
        self::assertSame([101], $this->search('product', tenant: 2)->keys());
    }

    public function test_words_past_the_term_limit_are_ignored(): void
    {
        $this->note(1, 1, 'the parcel arrived late');
        $this->variant('two-terms', maxTerms: 2);

        self::assertSame([], $this->search('submarine balloon parcel', ranking: 'two-terms')->keys());
        self::assertSame([1], $this->search('submarine parcel balloon', ranking: 'two-terms')->keys());
    }

    public function test_the_shipped_version_passes_no_operator_through(): void
    {
        $this->note(1, 1, 'the parcel arrived late');
        $this->note(2, 1, 'the parcel arrived early');

        self::assertSame(QuerySyntax::Words, ShippedRankings::keywordEnglishV1()->querySyntax);
        self::assertSame([1, 2], $this->search('parcel -late')->keys());
        // A minus or an exclamation mark excludes nothing: the word after it still counts as a match.
        self::assertSame([2, 1], $this->search('parcel -early')->keys());
        self::assertSame([2, 1], $this->search('parcel & !early')->keys());
    }
}
