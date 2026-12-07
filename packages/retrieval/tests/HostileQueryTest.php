<?php

declare(strict_types=1);

namespace Citable\Retrieval\Tests;

use Citable\Retrieval\Exceptions\InvalidQuery;
use Citable\Retrieval\Settings;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

final class HostileQueryTest extends TestCase
{
    /**
     * @return array<string, array{string, list<int>}>
     */
    public static function hostileQueries(): array
    {
        return [
            'single quote' => ["parcel' OR '1'='1", [1]],
            'statement end' => ["'); DROP TABLE notes; --", []],
            'double quotes' => ['"parcel" "; SELECT pg_sleep(10); "', [1]],
            'tsquery operators' => ['parcel & !late | <-> :* (', [1]],
            'only operators' => ['& | ! <-> ( ) :*', []],
            'negation stays text' => ['!parcel', [1]],
            'prefix marker stays text' => ['parc:*', []],
            'weight label stays text' => ['parcel:A', [1]],
            'backslashes' => ['par\\cel \\\' \\\\', []],
            'dollar quoting' => ['$$ parcel $body$', [1]],
            'question marks' => ['parcel ? ?? :name $1', [1]],
            'json breakers' => ['parcel "] } \\u0000 [{', [1]],
            'cast and comment' => ['parcel ::tsquery /* x */', [1]],
            'emoji and scripts' => ["parcel \u{1F4E6} \u{0437}\u{0430}\u{043A}\u{0430}\u{0437} \u{202E}", [1]],
            'long single word' => [str_repeat('a', 1000), []],
            'many words' => [implode(' ', array_map(static fn (int $n): string => "w{$n}", range(1, 200))), []],
        ];
    }

    /**
     * @param  list<int>  $expected
     */
    #[DataProvider('hostileQueries')]
    public function test_hostile_text_is_only_ever_data(string $query, array $expected): void
    {
        $this->note(1, 1, 'the parcel arrived late');
        $this->note(2, 2, 'the parcel of another tenant');

        $result = $this->search($query);

        self::assertSame($expected, $result->keys());
        self::assertSame(2, DB::table('notes')->count());
        self::assertSame($query, $this->record($result->recordId)['query_text']);
    }

    public function test_a_query_over_the_length_limit_is_refused_before_any_query_runs(): void
    {
        $before = $this->statementsRun();

        try {
            $this->search(str_repeat('a', 1001));
            self::fail('The search was not refused.');
        } catch (InvalidQuery) {
            self::assertSame($before, $this->statementsRun());
        }

        self::assertSame(0, $this->recordCount());
    }

    public function test_the_length_limit_counts_characters_and_is_a_setting(): void
    {
        $this->retrieverWith(new Settings(maxQueryLength: 5));

        self::assertSame([], $this->search("\u{00E9}\u{00E9}\u{00E9}\u{00E9}\u{00E9}")->keys());

        $this->expectException(InvalidQuery::class);
        $this->search('abcdef');
    }

    public function test_a_megabyte_of_text_is_refused(): void
    {
        $this->expectException(InvalidQuery::class);
        $this->search(str_repeat('parcel ', 150_000));
    }

    public function test_a_nul_character_is_refused(): void
    {
        $this->expectException(InvalidQuery::class);
        $this->search("parcel\0late");
    }

    public function test_text_that_is_not_utf8_is_refused(): void
    {
        $this->expectException(InvalidQuery::class);
        $this->search("parcel \xC3\x28");
    }
}
