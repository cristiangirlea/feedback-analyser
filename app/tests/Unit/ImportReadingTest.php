<?php

use App\Enums\RowReason;
use App\Imports\ColumnMapping;
use App\Imports\DedupKeys;
use App\Imports\MappedRow;
use App\Imports\Personal;
use App\Imports\Reading\CsvRecords;
use App\Imports\Reading\JsonArrayRecords;
use App\Imports\Reading\JsonLineRecords;
use App\Imports\Reading\JsonObjects;
use App\Imports\Reading\LineReader;
use App\Imports\Reading\Record;
use App\Imports\Reading\Records;
use App\Imports\RowMapper;
use App\Imports\Uploads;
use App\Imports\UploadUnavailable;
use Illuminate\Validation\ValidationException;

/*
 * The readers of an upload on their own: what a line, a CSV record and a JSON object are, what
 * makes one a bad row and what makes a file unreadable, that reading can go on from any record,
 * and that none of it needs more memory than the limit allows.
 */

/**
 * @return resource
 */
function streamOf(string $bytes)
{
    $stream = fopen('php://temp/maxmemory:0', 'w+b');
    fwrite($stream, $bytes);
    rewind($stream);

    return $stream;
}

/**
 * Every record as [line, values or reason code]; a file that cannot be read ends the list with its code.
 *
 * @return list<array{int, array<string, string>|string}|string>
 */
function readAll(Records $records): array
{
    $read = [];

    try {
        foreach ($records->records() as $record) {
            $read[] = [$record->line, $record->values ?? $record->problem->value];
        }
    } catch (UploadUnavailable $e) {
        $read[] = $e->reason;
    }

    return $read;
}

function csv(string $bytes, int $maxBytes = 1000, int $maxColumns = 50, bool $hasHeader = true, array $from = [0, 0]): CsvRecords
{
    return new CsvRecords(streamOf($bytes), $maxBytes, $maxColumns, $hasHeader, ...$from);
}

function jsonLines(string $bytes, int $maxBytes = 1000, int $depth = 4, int $keys = 20, array $from = [0, 0]): JsonLineRecords
{
    return new JsonLineRecords(streamOf($bytes), new JsonObjects($depth, $keys), $maxBytes, ...$from);
}

function jsonArray(string $bytes, int $maxBytes = 1000, int $depth = 4, int $keys = 20, array $from = [0, 0]): JsonArrayRecords
{
    return new JsonArrayRecords(streamOf($bytes), new JsonObjects($depth, $keys), $maxBytes, ...$from);
}

it('reads lines with either line ending, without a byte-order mark, and a last line that has no ending', function () {
    $reader = new LineReader(streamOf("\xEF\xBB\xBFone\r\ntwo\n\nlast"), 100);
    $lines = [];
    $offsets = [];

    while (($line = $reader->next()) !== null) {
        $lines[] = [$line[0], $line[1]];
        $offsets[] = $reader->offset();
    }

    expect($lines)->toBe([[1, 'one'], [2, 'two'], [3, ''], [4, 'last']])
        // The byte after each line, the mark and the line endings counted.
        ->and($offsets)->toBe([8, 12, 13, 17])
        ->and((new LineReader(streamOf(''), 100))->next())->toBeNull()
        ->and((new LineReader(streamOf("only\n"), 100))->next())->toBe([1, 'only', 0]);
});

it('goes on from a byte offset with the line number it is given', function () {
    $reader = new LineReader(streamOf("one\ntwo\nthree\n"), 100);
    $reader->seek(4, 1);

    expect($reader->next())->toBe([2, 'two', 0])
        ->and($reader->offset())->toBe(8)
        ->and($reader->line())->toBe(2);
});

it('reports a line longer than the limit without holding it, counts its quotes, and goes on with the next line', function () {
    // Eight megabytes on one line, in a stream that lives on disk, with three quotes somewhere in it.
    $stream = fopen('php://temp/maxmemory:0', 'w+b');
    fwrite($stream, "before\n");

    for ($written = 0; $written < 8 * 1024 * 1024; $written += 65536) {
        fwrite($stream, str_repeat('x', 65535).($written < 3 * 65536 ? '"' : 'x'));
    }

    fwrite($stream, "\nafter\n");
    rewind($stream);

    $reader = new LineReader($stream, 1024);
    memory_reset_peak_usage();
    $before = memory_get_peak_usage();
    $lines = [$reader->next(), $reader->next(), $reader->next(), $reader->next()];

    expect($lines)->toBe([[1, 'before', 0], [2, null, 3], [3, 'after', 0], null])
        ->and(memory_get_peak_usage() - $before)->toBeLessThan(1024 * 1024);
});

it('reads quoted CSV fields with delimiters, doubled quotes and newlines, numbering a record by its first line', function () {
    $file = "id,comment,note\n"
        ."1,\"Late, twice\",a\n"
        ."2,\"She said \"\"never again\"\"\",b\n"
        ."3,\"first line\nsecond line\nthird\",c\n"
        ."\n"
        ."4,plain,d\n";

    expect(readAll(csv($file)))->toBe([
        [2, ['id' => '1', 'comment' => 'Late, twice', 'note' => 'a']],
        [3, ['id' => '2', 'comment' => 'She said "never again"', 'note' => 'b']],
        [4, ['id' => '3', 'comment' => "first line\nsecond line\nthird", 'note' => 'c']],
        [8, ['id' => '4', 'comment' => 'plain', 'note' => 'd']],
    ]);
});

it('names the columns by position when the first row holds none, and reads that row as a row', function () {
    $file = "My parcel never arrived,4\nStill waiting,2\n";

    expect(csv($file, hasHeader: false)->columns())->toBe(['column_1', 'column_2'])
        ->and(readAll(csv($file, hasHeader: false)))->toBe([
            [1, ['column_1' => 'My parcel never arrived', 'column_2' => '4']],
            [2, ['column_1' => 'Still waiting', 'column_2' => '2']],
        ]);
});

it('finds the delimiter from the first row and ignores a byte-order mark before it', function (string $delimiter) {
    $file = "\xEF\xBB\xBFid{$delimiter}comment\r\n7{$delimiter}fine, thanks\r\n";

    expect(csv($file)->columns())->toBe(['id', 'comment'])
        ->and(readAll(csv($file)))->toBe([[2, ['id' => '7', 'comment' => 'fine, thanks']]]);
})->with([';', "\t", '|']);

it('chooses the delimiter that splits the first records alike, not the one the first record happens to hold', function (string $file, bool $hasHeader, array $columns, array|string $first) {
    expect(csv($file, hasHeader: $hasHeader)->columns())->toBe($columns)
        ->and(readAll(csv($file, hasHeader: $hasHeader))[0][1])->toBe($first);
})->with([
    'a comma in the first comment of a semicolon file' => [
        "Great, thanks;web\nSlow delivery;store\nFine;web\n", false,
        ['column_1', 'column_2'], ['column_1' => 'Great, thanks', 'column_2' => 'web'],
    ],
    'the same with column names' => [
        "comment, as written;channel\nGreat, thanks;web\nSlow delivery;store\n", true,
        ['comment, as written', 'channel'], ['comment, as written' => 'Great, thanks', 'channel' => 'web'],
    ],
    'two candidates that both fit: the one that gives more columns' => [
        "a,b;c;d\ne,f;g;h\n", false,
        ['column_1', 'column_2', 'column_3'], ['column_1' => 'a,b', 'column_2' => 'c', 'column_3' => 'd'],
    ],
    'one column, with a delimiter in a later row only' => [
        "comment\nfine, thanks\nlate\n", true,
        ['comment'], RowReason::MalformedRow->value,
    ],
    'a ragged file: the delimiter most records agree on' => [
        "id;comment\n1;fine, thanks\n2;late\n3;slow;very\n", true,
        ['id', 'comment'], ['id' => '1', 'comment' => 'fine, thanks'],
    ],
]);

it('cannot give a file its columns when two delimiters fit its first records equally well', function (string $file, bool $hasHeader) {
    expect(fn () => csv($file, hasHeader: $hasHeader)->columns())->toThrow(UploadUnavailable::class, 'delimiter_unclear')
        ->and(readAll(csv($file, hasHeader: $hasHeader)))->toBe(['delimiter_unclear']);
})->with([
    'one record that either splits in two' => ["Great, thanks;web\n", false],
    'the same as column names' => ["comment, text;channel\n", true],
    'a semicolon in every comment of a comma file' => ["Late; again,web\nSlow; very,store\nFine; thanks,web\n", false],
    'every record splits in two either way' => ["a,b;c\nd,e;f\n", false],
]);

it('keeps a cell that looks like a formula exactly as it is written', function (string $cell) {
    $quoted = '"'.str_replace('"', '""', $cell).'"';

    expect(readAll(csv("comment,n\n{$quoted},1\n")))->toBe([[2, ['comment' => $cell, 'n' => '1']]]);
})->with(['=SUM(A1:A9)', '+1+1', '-2+3', '@cmd', "=cmd|' /C calc'!A0", '=HYPERLINK("http://example.invalid","x")']);

it('makes a bad row of a CSV record it cannot read, and reads the rows after it', function () {
    $file = "id,comment\n"
        ."1,fine\n"
        ."2,too,many\n"
        ."3\n"
        ."4,\xC3\x28 not utf-8\n"
        .'5,'.str_repeat('y', 300)."\n"
        .'6,"'.str_repeat("z\n", 200)."\"\n"
        ."7,fine again\n"
        ."8,\"never closed\n";

    expect(readAll(csv($file, maxBytes: 200)))->toBe([
        [2, ['id' => '1', 'comment' => 'fine']],
        [3, RowReason::MalformedRow->value],
        [4, RowReason::MalformedRow->value],
        [5, RowReason::InvalidEncoding->value],
        [6, RowReason::LineTooLong->value],
        // A quoted field that grew past the limit is read past to its closing quote, as one bad row.
        [7, RowReason::LineTooLong->value],
        [208, ['id' => '7', 'comment' => 'fine again']],
        // The file ends inside a quoted field.
        [209, RowReason::MalformedRow->value],
    ]);
});

it('rejects a whole record whose quoted field crosses a line longer than the limit, and none of its pieces becomes a row', function (string $long, array $expected) {
    $file = "id,comment\n"
        ."1,\"it starts here\n"
        .$long."\n"
        ."9,this looks like a row but may be inside the field\n"
        ."and here the field ends\",x\n"
        ."2,fine\n";

    expect(readAll(csv($file, maxBytes: 200)))->toBe($expected);
})->with([
    'the long line is all inside the field' => [
        str_repeat('x', 500),
        [[2, RowReason::LineTooLong->value], [6, ['id' => '2', 'comment' => 'fine']]],
    ],
    'the long line holds doubled quotes, and the field goes on' => [
        str_repeat('x', 250).'""'.str_repeat('x', 250),
        [[2, RowReason::LineTooLong->value], [6, ['id' => '2', 'comment' => 'fine']]],
    ],
    'the long line closes the field, so the next line is a row' => [
        str_repeat('x', 500).'",tail',
        [[2, RowReason::LineTooLong->value], [4, ['id' => '9', 'comment' => 'this looks like a row but may be inside the field']], [5, RowReason::MalformedRow->value]],
    ],
]);

it('cannot give a file its columns when the first row is no list of names, and says which way', function (string $first, string $reason) {
    expect(fn () => csv($first."\n1,2\n")->columns())->toThrow(UploadUnavailable::class, $reason)
        ->and(readAll(csv($first."\n1,2\n")))->toBe([$reason]);
})->with([
    ['a,a', 'no_columns'],
    ['a,', 'no_columns'],
    [str_repeat('n', 65).',b', 'column_name_invalid'],
    ["a,\x01b", 'column_name_invalid'],
    ["a,b\xC3\x28", 'no_columns'],
    ['My parcel never arrived and nobody answered the phone at all the two times I called', 'column_name_invalid'],
]);

it('refuses more columns than the limit, also when they are named by position', function () {
    expect(fn () => csv("a,b,c\n1,2,3\n", maxColumns: 2)->columns())->toThrow(UploadUnavailable::class, 'too_many_columns')
        ->and(fn () => csv("a,b,c\n1,2,3\n", maxColumns: 2, hasHeader: false)->columns())->toThrow(UploadUnavailable::class, 'too_many_columns')
        ->and(fn () => csv('', hasHeader: false)->columns())->toThrow(UploadUnavailable::class, 'no_columns');
});

it('reads one JSON object per line as columns named by key path', function () {
    $file = '{"id": 7, "review": {"text": "Late again", "stars": 2.5}, "ok": true, "tags": ["a"], "none": null}'."\n"
        ."\n"
        .'{"id": "8"}'."\n"
        ."[1, 2]\n"
        ."not json\n"
        .'{"a": {"b": {"c": {"d": {"e": 1}}}}}'."\n"
        .'{"text": "'."\xC3\x28".'"}'."\n"
        .'{"review.text": "one", "review": {"text": "another"}}'."\n";

    expect(readAll(jsonLines($file)))->toBe([
        [1, ['id' => '7', 'review.text' => 'Late again', 'review.stars' => '2.5', 'ok' => 'true']],
        [3, ['id' => '8']],
        [4, RowReason::MalformedRow->value],
        [5, RowReason::MalformedRow->value],
        // Deeper than the limit.
        [6, RowReason::MalformedRow->value],
        [7, RowReason::InvalidEncoding->value],
        // Two properties that come to one column name: neither value is taken.
        [8, RowReason::DuplicateColumn->value],
    ]);
});

it('cannot read a JSON file with a property name that cannot be a column name, whatever its value', function (string $object) {
    expect(readAll(jsonLines('{"text": "fine"}'."\n".$object."\n".'{"text": "never read"}'."\n")))
        ->toBe([[1, ['text' => 'fine']], 'column_name_invalid']);
})->with([
    'a sentence as a name' => ['{"My parcel never arrived and nobody answered the phone at all the two times I called": 1}'],
    'a path that is too long' => ['{"'.str_repeat('a', 40).'": {"'.str_repeat('b', 30).'": 1}}'],
    'a control character' => ['{"na\u0007me": 1}'],
    'a long name of a null' => ['{"'.str_repeat('n', 65).'": null}'],
    'a long name of a list' => ['{"'.str_repeat('n', 65).'": [1]}'],
]);

it('makes a bad row of a JSON object with more keys than the limit, wherever they are', function () {
    $wide = json_encode(array_combine(array_map(fn (int $n): string => "k{$n}", range(1, 6)), range(1, 6)));
    $inList = json_encode(['text' => 'x', 'list' => range(1, 6)]);

    expect(readAll(jsonLines($wide."\n".$inList."\n".'{"text": "x"}'."\n", keys: 5)))->toBe([
        [1, RowReason::MalformedRow->value],
        [2, RowReason::MalformedRow->value],
        [3, ['text' => 'x']],
    ]);
});

it('reads a JSON array element by element, numbering by place, whatever a string holds', function () {
    $file = "\xEF\xBB\xBF".' [ {"text": "has ] and } and , and \" inside", "n": 1},{"text":"two","more":{"deep":[1,{"x":2}]}} ,'."\n"
        .' 5, "loose", {"text": "last"} ] '."\n";

    expect(readAll(jsonArray($file)))->toBe([
        [1, ['text' => 'has ] and } and , and " inside', 'n' => '1']],
        [2, ['text' => 'two']],
        [3, RowReason::MalformedRow->value],
        [4, RowReason::MalformedRow->value],
        [5, ['text' => 'last']],
    ]);
});

it('reads a JSON array larger than its read buffer, and skips an element longer than the limit', function () {
    $elements = [];

    foreach (range(1, 3000) as $n) {
        $elements[] = json_encode(['text' => "comment {$n} with a backslash \\ and a quote \"", 'n' => $n]);
    }

    $elements[1499] = json_encode(['text' => str_repeat('long ', 1000)]);
    $read = readAll(jsonArray('['.implode(',', $elements).']', maxBytes: 500));

    expect($read)->toHaveCount(3000)
        ->and($read[0])->toBe([1, ['text' => 'comment 1 with a backslash \\ and a quote "', 'n' => '1']])
        ->and($read[1499])->toBe([1500, RowReason::LineTooLong->value])
        ->and($read[2999])->toBe([3000, ['text' => 'comment 3000 with a backslash \\ and a quote "', 'n' => '3000']]);
});

it('reads a JSON array strictly: what is not one array of values cannot be read', function (string $file, array $expected) {
    expect(readAll(jsonArray($file)))->toBe($expected);
})->with([
    'an empty array' => ['[]', []],
    'an empty array with space' => [" [ \n ] \n", []],
    'a skipped element' => ['[{"text":"first"},,{"text":"second"}]', [[1, ['text' => 'first']], 'invalid_json']],
    'a comma first' => ['[,{"text":"first"}]', ['invalid_json']],
    // After an element only a comma or the closing bracket may follow: two elements are never read as one.
    'no comma between the first two' => ['[{"text":"one"} {"text":"two"},{"text":"three"}]', [[1, ['text' => 'one']], 'invalid_json']],
    'no comma before the last' => ['[{"text":"one"},{"text":"two"}{"text":"three"}]', [[1, ['text' => 'one']], [2, ['text' => 'two']], 'invalid_json']],
    'no comma between two on two lines' => ["[{\"text\":\"one\"}\n{\"text\":\"two\"}]", [[1, ['text' => 'one']], 'invalid_json']],
    'no comma between numbers' => ['[1 2]', [[1, 'malformed_row'], 'invalid_json']],
    'no comma between strings' => ['["one" "two"]', [[1, 'malformed_row'], 'invalid_json']],
    'no comma and no space between strings' => ['["one""two"]', [[1, 'malformed_row'], 'invalid_json']],
    'no comma and no space between objects' => ['[{"text":"one"}{"text":"two"}]', [[1, ['text' => 'one']], 'invalid_json']],
    'no comma after a list' => ['[[1,2] {"text":"two"}]', [[1, 'malformed_row'], 'invalid_json']],
    'a word after an element' => ['[{"text":"one"} and more]', [[1, ['text' => 'one']], 'invalid_json']],
    'space and lines around every comma' => ["[ {\"text\":\"one\"} \n,\n [1, [2]] , \"three\" ,4,{\"text\":\"five\"}\n]", [[1, ['text' => 'one']], [2, 'malformed_row'], [3, 'malformed_row'], [4, 'malformed_row'], [5, ['text' => 'five']]]],
    'a comma last' => ['[{"text":"first"},]', [[1, ['text' => 'first']], 'invalid_json']],
    'something after the array' => ['[{"text":"first"}] trailing', [[1, ['text' => 'first']], 'invalid_json']],
    'a second array' => ['[{"text":"first"}][{"text":"second"}]', [[1, ['text' => 'first']], 'invalid_json']],
    'no closing bracket' => ['[{"text":"first"},{"text":"second"}', [[1, ['text' => 'first']], [2, ['text' => 'second']], 'invalid_json']],
    'an end inside an element' => ['[{"text":"first"},{"text":"sec', [[1, ['text' => 'first']], 'invalid_json']],
    'not an array' => ['"just a string"', ['invalid_json']],
    'nothing' => ['', ['invalid_json']],
]);

it('goes on after any record, from the place that record gives, and reads the same rest', function (Closure $open, string $file) {
    $whole = [];

    foreach ($open($file, [0, 0])->records() as $record) {
        $whole[] = [$record->line, $record->values ?? $record->problem->value, $record->next];
    }

    expect(count($whole))->toBeGreaterThan(4);

    foreach ($whole as $index => [, , $next]) {
        $rest = [];

        foreach ($open($file, $next)->records() as $record) {
            $rest[] = [$record->line, $record->values ?? $record->problem->value, $record->next];
        }

        expect($rest)->toBe(array_slice($whole, $index + 1), "after record {$index}");
    }
})->with([
    'csv' => [fn (string $file, array $from) => csv($file, maxBytes: 60, from: $from), "\xEF\xBB\xBFid,comment\r\n1,\"two\nlines\"\r\n\r\n2,".str_repeat('y', 80)."\r\n3,bad,row\r\n4,\"quoted \"\"word\"\"\"\r\n5,last"],
    'csv without column names' => [fn (string $file, array $from) => csv($file, hasHeader: false, from: $from), "first,1\nsecond,2\n\"third\nline\",3\nfourth\nfifth,5\n"],
    'json lines' => [fn (string $file, array $from) => jsonLines($file, maxBytes: 60, from: $from), "{\"text\": \"one\"}\n\nnot json\n{\"text\": \"".str_repeat('y', 80)."\"}\n{\"text\": \"four\"}\n{\"text\": \"five\"}"],
    'a json array' => [fn (string $file, array $from) => jsonArray($file, maxBytes: 60, from: $from), "\xEF\xBB\xBF[{\"text\": \"one, [two]\"} ,\n 7,{\"text\": \"".str_repeat('y', 80).'"},{"text":"four"}, {"text":"five"} ]'],
]);

it('tells what a file is from its first bytes, never from its name', function (string $bytes, ?string $format) {
    $path = tempnam(sys_get_temp_dir(), 'sniff');
    file_put_contents($path, $bytes);

    try {
        expect(Uploads::sniff($path))->toBe($format);
    } finally {
        unlink($path);
    }
})->with([
    'csv' => ["id,comment\n1,fine\n", 'csv'],
    'csv with a mark' => ["\xEF\xBB\xBFid,comment\n", 'csv'],
    'json array' => [" \n[{\"a\": 1}]", 'json'],
    'json lines' => ["{\"a\": 1}\n{\"a\": 2}\n", 'ndjson'],
    'empty' => ['', null],
    'only space' => [" \n ", null],
    'zip' => ["PK\x03\x04\x14\x00\x00\x00", null],
    'gzip' => ["\x1F\x8B\x08\x00rest", null],
    'utf-16' => ["i\x00d\x00,\x00c\x00", null],
    'pdf' => ['%PDF-1.7 text', null],
]);

it('keeps only the mapped columns of a record, and judges the row', function () {
    $mapper = new RowMapper(ColumnMapping::from([
        'text' => 'comment', 'external_id' => 'id', 'date' => 'when', 'rating' => 'stars', 'language' => 'lang', 'labels' => ['product', 'channel'],
    ]), 50);
    $row = fn (array $values): MappedRow => $mapper->map(Record::of(9, $values + ['email' => 'ada@example.test', 'name' => 'Ada Lovelace'], [120, 9]));

    $good = $row(['comment' => '  Late again  ', 'id' => 'A-17', 'when' => '2026-03-01T10:30:00+02:00', 'stars' => '4', 'lang' => 'EN', 'product' => 'Parcel', 'channel' => 'ada@example.test']);

    expect($good->isGood())->toBeTrue()
        ->and(get_object_vars($good))->toBe([
            'line' => 9, 'problem' => null, 'text' => 'Late again', 'externalId' => 'A-17', 'date' => '2026-03-01T08:30:00Z',
            'rating' => 4, 'language' => 'en', 'labels' => ['product' => 'Parcel'], 'next' => [120, 9],
        ])
        ->and($row(['comment' => ' '])->problem)->toBe(RowReason::MissingText)
        ->and($row(['comment' => ' '])->next)->toBe([120, 9])
        ->and($row([])->problem)->toBe(RowReason::MissingText)
        ->and($row(['comment' => str_repeat('é', 51)])->problem)->toBe(RowReason::TextTooLong)
        ->and($row(['comment' => str_repeat('é', 50)])->problem)->toBeNull()
        ->and($mapper->map(Record::bad(3, RowReason::LineTooLong, [7, 3]))->problem)->toBe(RowReason::LineTooLong)
        ->and($mapper->map(Record::bad(3, RowReason::LineTooLong, [7, 3]))->next)->toBe([7, 3]);
});

it('accepts ISO dates only and whole ratings from 0 to 100', function (string $column, string $value, bool $good) {
    $mapper = new RowMapper(ColumnMapping::from(['text' => 'comment', 'date' => 'when', 'rating' => 'stars']), 50);
    $row = $mapper->map(Record::of(1, ['comment' => 'fine', $column => $value]));

    expect($row->isGood())->toBe($good);

    if (! $good) {
        expect($row->problem)->toBe($column === 'when' ? RowReason::InvalidDate : RowReason::InvalidRating);
    }
})->with([
    ['when', '2026-02-28', true], ['when', '2026-02-28 23:59', true], ['when', '2026-02-28T23:59:59.123Z', true], ['when', '', true],
    ['when', '2026-02-30', false], ['when', '28/02/2026', false], ['when', '02-28-2026', false], ['when', 'yesterday', false],
    ['when', '2026-02-28T25:00', false], ['when', '=TODAY()', false],
    ['stars', '0', true], ['stars', '100', true], ['stars', '', true],
    ['stars', '101', false], ['stars', '-1', false], ['stars', '4.5', false], ['stars', 'five', false], ['stars', '=5', false],
]);

it('drops a label or an external id that looks personal or like free text, and keeps a plain id', function () {
    expect(Personal::label('Parcel delivery'))->toBe('Parcel delivery')
        ->and(Personal::label('ada@example.test'))->toBeNull()
        ->and(Personal::label('+44 20 7946 0000'))->toBeNull()
        ->and(Personal::label('(020) 7946-0000'))->toBeNull()
        ->and(Personal::label('the parcel came late again'))->toBeNull()
        ->and(Personal::label(str_repeat('a', 101)))->toBeNull()
        ->and(Personal::label('  '))->toBeNull()
        // An order number is a run of digits, not a phone number.
        ->and(Personal::externalId('4407946000012'))->toBe('4407946000012')
        ->and(Personal::externalId('ORD-2026-000017'))->toBe('ORD-2026-000017')
        ->and(Personal::externalId('ada@example.test'))->toBeNull();
});

it('refuses a mapping that is not one, naming a fixed field and nothing that was sent', function (array $mapping, string $field) {
    try {
        ColumnMapping::from($mapping);
        $errors = null;
    } catch (ValidationException $e) {
        $errors = $e->errors();
    }

    expect($errors)->not->toBeNull()
        ->and(array_keys($errors))->toBe([$field])
        ->and(json_encode($errors))->not->toContain('Private', 'sent by');
})->with([
    'no text' => [['external_id' => 'id'], 'column_mapping.text'],
    'one column in two roles' => [['text' => 'comment', 'external_id' => 'comment'], 'column_mapping'],
    'a label twice' => [['text' => 'comment', 'labels' => ['a', 'a']], 'column_mapping'],
    'six labels' => [['text' => 'comment', 'labels' => ['a', 'b', 'c', 'd', 'e', 'f']], 'column_mapping.labels'],
    'an unknown role' => [['text' => 'comment', 'Private feedback' => 'sent by a client'], 'column_mapping'],
    'labels by name' => [['text' => 'comment', 'labels' => ['Private feedback' => 'sent by a client']], 'column_mapping.labels'],
    'a label that is no text' => [['text' => 'comment', 'labels' => [['Private feedback']]], 'column_mapping.labels'],
    'a name too long' => [['text' => str_repeat('c', 65)], 'column_mapping.text'],
    'a column that is no name' => [['text' => ['Private feedback']], 'column_mapping.text'],
    'a NUL in a name' => [['text' => "Private feedback\u{0000}"], 'column_mapping.text'],
    'a control character in a name' => [['text' => 'comment', 'date' => "Private\u{0007}"], 'column_mapping.date'],
    'a name that is not UTF-8' => [['text' => 'comment', 'rating' => "Private\xC3\x28"], 'column_mapping.rating'],
    'a control character in a label' => [['text' => 'comment', 'labels' => ["Private\u{001B}"]], 'column_mapping.labels'],
]);

it('makes a dedup key from the workspace, the source and the mapped fields, with a key from the settings', function () {
    $row = fn (array $fields): MappedRow => new MappedRow(1, null, ...$fields);
    $plain = ['text' => 'Great'];
    $keys = new DedupKeys(1, 2);

    $first = $keys->for($row($plain));
    $second = $keys->for($row($plain));
    $third = $keys->for($row($plain));

    // Three identical answers get three keys, and a fresh read of the same file gets the same three.
    expect([$first, $second, $third])->each->toMatch('/^[0-9a-f]{64}$/')
        ->and(array_unique([$first, $second, $third]))->toHaveCount(3);

    $again = new DedupKeys(1, 2);
    expect($again->forBatch([$row($plain), $row($plain), $row($plain)]))->toBe([$first, $second, $third]);

    // Another workspace, another source, another field or another key: another hash.
    expect((new DedupKeys(9, 2))->for($row($plain)))->not->toBe($first)
        ->and((new DedupKeys(1, 9))->for($row($plain)))->not->toBe($first)
        ->and((new DedupKeys(1, 2))->for($row(['text' => 'Great', 'rating' => 5])))->not->toBe($first)
        ->and((new DedupKeys(1, 2))->for($row(['text' => 'Great', 'labels' => ['product' => 'Parcel']])))->not->toBe($first);

    config(['imports.dedup_key' => str_repeat('another-key-', 4)]);
    expect((new DedupKeys(1, 2))->for($row($plain)))->not->toBe($first);
});

it('covers the external id alone when there is one, and the place among twins for every row without one, dated or not', function () {
    $keys = new DedupKeys(1, 2);
    $withId = fn (string $text): MappedRow => new MappedRow(1, null, $text, 'A-17');
    $dated = fn (): MappedRow => new MappedRow(1, null, 'Great', null, '2026-03-01T00:00:00Z');

    $three = [$keys->for($dated()), $keys->for($dated()), $keys->for($dated())];

    expect($keys->for($withId('first wording')))->toBe($keys->for($withId('second wording')))
        // Three identical dated rows are three rows, and the same three when the file is read again.
        ->and(array_unique($three))->toHaveCount(3)
        ->and((new DedupKeys(1, 2))->forBatch([$dated(), $dated(), $dated()]))->toBe($three)
        ->and($three)->not->toContain((new DedupKeys(1, 2))->for(new MappedRow(1, null, 'Great')))
        // A bad row has no key.
        ->and((new DedupKeys(1, 2))->forBatch([new MappedRow(1, RowReason::MissingText), $dated()]))->toBe([null, $three[0]]);
});

it('finds the place of a row among twins already written without reading them again, in a few questions', function (int $earlier) {
    $twin = fn (): MappedRow => new MappedRow(1, null, 'Great');
    $other = fn (): MappedRow => new MappedRow(1, null, 'Unlike any other');

    // The keys a run from the start gives, and what a later run can ask of them.
    $fromStart = (new DedupKeys(1, 2))->forBatch([...array_map($twin, range(1, $earlier + 2)), $other()]);
    $written = array_slice($fromStart, 0, $earlier);
    $questions = 0;
    $later = new DedupKeys(1, 2, function (array $asked) use ($written, &$questions): array {
        $questions++;

        return array_values(array_intersect($asked, $written));
    });

    expect($later->forBatch([$twin(), $other(), $twin()]))->toBe([$fromStart[$earlier], $fromStart[$earlier + 2], $fromStart[$earlier + 1]])
        // Doubling and halving, for every kind of row at once: far fewer questions than twins.
        ->and($questions)->toBeLessThanOrEqual(2 * (int) ceil(log($earlier + 2, 2)) + 2);

    // A kind of row that was met is not asked about again.
    $before = $questions;
    $later->forBatch([$twin(), $other()]);
    expect($questions)->toBe($before);
})->with([0, 1, 2, 3, 7, 8, 1000]);

it('refuses to make keys without a key of at least 32 bytes', function (string $key) {
    config(['imports.dedup_key' => $key]);

    expect(DedupKeys::isConfigured())->toBeFalse()
        ->and(fn () => new DedupKeys(1, 2))->toThrow(RuntimeException::class);
})->with(['', 'short']);

it('never shows or serialises the fields of a row', function () {
    $row = new MappedRow(4, null, 'Ada Lovelace wrote this');
    $record = Record::of(4, ['comment' => 'Ada Lovelace wrote this']);

    expect(print_r($row, true))->not->toContain('Ada')
        ->and(print_r($record, true))->not->toContain('Ada')
        ->and(fn () => serialize($row))->toThrow(LogicException::class);
});
