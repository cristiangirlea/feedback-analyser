<?php

declare(strict_types=1);

namespace Citable\Retrieval\Tests;

use Citable\Retrieval\Answer\AnswerOutcome;
use Citable\Retrieval\Answer\Citation;
use Citable\Retrieval\Answer\Claim;
use Citable\Retrieval\Answer\DroppedClaim;
use Citable\Retrieval\Answer\DropReason;
use Citable\Retrieval\Answer\Passage;
use Citable\Retrieval\Answer\WrittenAnswer;
use Citable\Retrieval\Operator;
use Citable\Retrieval\Scope;
use Citable\Retrieval\Testing\ScriptedWriter;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

final class AnswerCitationTest extends AnswerTestCase
{
    /** @return array<string, array{Claim, DropReason}> */
    public static function badClaims(): array
    {
        $good = new Citation(1, 'parcel');
        $bad = new Citation(1, 'parxel');
        $unknown = new Citation(9, 'parcel');

        return [
            'no citation' => [new Claim('', []), DropReason::NoCitation],
            'invented key' => [new Claim('A', [$unknown]), DropReason::UnknownKey],
            'text key' => [new Claim('A', [new Citation('1', 'parcel')]), DropReason::UnknownKey],
            'letter' => [new Claim('A', [$bad]), DropReason::InvalidQuote],
            'case' => [new Claim('A', [new Citation(1, 'Parcel')]), DropReason::InvalidQuote],
            'space' => [new Claim('A', [new Citation(1, 'parcel arrived')]), DropReason::InvalidQuote],
            'empty quote' => [new Claim('A', [new Citation(1, '')]), DropReason::InvalidQuote],
            'blank quote' => [new Claim('A', [new Citation(1, "\u{00a0}")]), DropReason::InvalidQuote],
            'empty claim' => [new Claim('', [$good]), DropReason::BlankClaim],
            'blank claim' => [new Claim(" \n\u{2003}", [$good]), DropReason::BlankClaim],
            'bad second quote' => [new Claim('A', [$good, $bad]), DropReason::InvalidQuote],
            'bad second key' => [new Claim('A', [$good, $unknown]), DropReason::UnknownKey],
            'key before quote' => [new Claim('', [$bad, $unknown]), DropReason::UnknownKey],
            'quote before claim' => [new Claim('', [$bad]), DropReason::InvalidQuote],
        ];
    }

    #[DataProvider('badClaims')]
    public function test_a_bad_claim_is_dropped_whole_for_its_first_failure(Claim $claim, DropReason $reason): void
    {
        $this->note(1, 1, "The parcel  arrived\u{00a0}late");
        $writer = $this->bindWriter(new ScriptedWriter(new WrittenAnswer('writer@2', [$claim])));
        $answer = $this->ask();

        self::assertRefusedFor($answer, AnswerOutcome::NoClaims);
        self::assertSame([], $answer->claims);
        self::assertSame([], $answer->citedKeys());
        self::assertEquals([new DroppedClaim($claim, $reason)], $answer->dropped);
        self::assertDroppedFor($answer, $reason);
        self::assertSame('writer@2', $answer->writer);
        self::assertCount(1, $writer->calls());
        self::assertSame('no_claims', $this->answerRecord($answer)['outcome']);
    }

    public function test_kept_claims_and_distinct_keys_follow_first_appearance(): void
    {
        $this->note(1, 1, 'parcel arrived');
        $this->note(2, 1, 'parcel delayed');
        $citation = new Citation(2, 'delayed');
        $first = new Claim('Late', [&$citation, new Citation(2, 'parcel')]);
        $second = new Claim('Sent', [new Citation(1, 'arrived'), new Citation(2, 'parcel')]);
        $this->bindWriter(new ScriptedWriter(new WrittenAnswer('writer@2', [
            $first, new Claim('Wrong row', [new Citation(1, 'delayed')]), $second,
        ])));
        $answer = $this->ask();

        self::assertEquals([$first, $second], $answer->claims);
        self::assertDroppedFor($answer, DropReason::InvalidQuote);
        $citation = new Citation(7, 'replaced');
        self::assertAnsweredWithKeys($answer, [2, 1]);
        self::assertSame('delayed', $answer->claims[0]->citations[0]->quote);
    }

    public function test_all_passages_are_read_once_in_hit_order_and_checked_against_the_current_scope(): void
    {
        $long = str_repeat('far away ', 100).'parcel arrived';
        $this->note(1, 1, $long);
        $this->note(9, 1, 'first pass', title: 'parcel');
        foreach ([2, 3, 4, 5] as $id) {
            $this->note($id, 1, 'parcel');
        }
        $this->note(6, 2, 'parcel');
        $this->note(7, 1, 'parcel', columns: ['rating' => 1]);
        $rating = 3;
        $scope = Scope::where('tenant_id', 1)->andWhere('team', 'none')->filter('rating', Operator::In, [&$rating]);
        $reads = [];
        DB::listen(static function (QueryExecuted $event) use (&$reads, &$rating): void {
            if (str_contains($event->sql, 'insert into "retrieval_searches"')) {
                DB::table('notes')->where('id', 2)->update(['tenant_id' => 2]);
                DB::table('notes')->where('id', 3)->update(['rating' => 1]);
                DB::table('notes')->where('id', 4)->update(['team' => 'south']);
                DB::table('notes')->where('id', 5)->delete();
                $rating = 1;
            }
            if (str_contains($event->sql, 'AS passage')) {
                $reads[] = $event->bindings;
            }
        });
        $claims = [new Claim('Arrived', [new Citation(1, 'parcel arrived')])];
        foreach ([2, 3, 4, 5, 6, 7] as $id) {
            $claims[] = new Claim('Outside', [new Citation($id, 'parcel')]);
        }
        $writer = $this->bindWriter(new ScriptedWriter(new WrittenAnswer('writer@1', $claims)));
        $answer = $this->ask(scope: $scope);

        self::assertEqualsCanonicalizing([1, 2, 3, 4, 5, 9], $answer->search->keys());
        self::assertSame([[1, 'none', 3, ...$answer->search->keys()]], $reads);
        self::assertEquals([new Passage(9, 'first pass'), new Passage(1, $long)], $writer->calls()[0]['passages']);
        self::assertSame('When was it sent?', $writer->calls()[0]['question']);
        self::assertAnsweredWithKeys($answer, [1]);
        self::assertSame(array_fill(0, 6, DropReason::UnknownKey), array_column($answer->dropped, 'reason'));
    }

    public function test_a_deleted_last_hit_leaves_nothing_for_the_writer(): void
    {
        $this->note(1, 1, 'parcel');
        DB::listen(static function (QueryExecuted $event): void {
            if (str_contains($event->sql, 'insert into "retrieval_searches"')) {
                DB::table('notes')->delete();
            }
        });
        $writer = $this->bindWriter();
        $answer = $this->ask();

        self::assertSame([1], $answer->search->keys());
        self::assertRefusedFor($answer, AnswerOutcome::NothingFound);
        self::assertWriterNotCalled($writer);
    }

    public function test_text_keys_stay_text(): void
    {
        DB::statement('ALTER TABLE notes ALTER COLUMN id TYPE text');
        $this->note(1, 1, 'parcel');
        $this->bindWriter(new ScriptedWriter(new WrittenAnswer('writer@1', [
            new Claim('Text', [new Citation('1', 'parcel')]),
            new Claim('Integer', [new Citation(1, 'parcel')]),
        ])));

        $answer = $this->ask();
        self::assertAnsweredWithKeys($answer, ['1']);
        self::assertDroppedFor($answer, DropReason::UnknownKey);
    }
}
