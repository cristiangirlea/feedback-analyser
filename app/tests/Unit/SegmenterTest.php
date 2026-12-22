<?php

use App\Masking\SentenceSplitter;
use App\Segmentation\Segment;
use App\Segmentation\Segmenter;
use Random\Engine\Mt19937;
use Random\Randomizer;

/*
 * The clause rules work on synthetic text only. Dashes other than the hyphen, marks, joiners and
 * right-to-left letters are written as escapes, so what a test holds can be read.
 */

/**
 * @return list<string>
 */
function segmentTexts(string $text, bool $clauses = true, ?string $language = 'en'): array
{
    return array_map(fn (Segment $segment): string => $segment->text, (new Segmenter($clauses, 'en'))->segment($text, $language));
}

// In order from 0, each starting where the one before ended, as long as its text, and together the text byte for byte.
function assertSegmentsRebuild(string $text, array $segments): void
{
    $joined = '';
    $end = 0;
    $ordinals = [];
    $gaps = 0;

    foreach ($segments as $segment) {
        $ordinals[] = $segment->ordinal;
        $gaps += $segment->start === $end && $segment->end === $segment->start + mb_strlen($segment->text, 'UTF-8') && $segment->text !== '' ? 0 : 1;
        $end = $segment->end;
        $joined .= $segment->text;
    }

    expect($ordinals)->toBe($segments === [] ? [] : range(0, count($segments) - 1))
        ->and($gaps)->toBe(0)
        ->and($end)->toBe(mb_strlen($text, 'UTF-8'))
        ->and($joined === $text)->toBeTrue();
}

/**
 * ICU's own grapheme boundaries, in bytes.
 *
 * @return list<int>
 */
function graphemeBytesOf(string $text): array
{
    $iterator = IntlBreakIterator::createCharacterInstance('');
    $iterator->setText($text);

    return iterator_to_array($iterator, false);
}

function hasWord(string $text): bool
{
    return preg_match('/[\p{L}\p{N}]/u', $text) === 1;
}

// What every result must hold, whatever the rules: offsets, graphemes, the sentences kept apart, a word in each clause.
function assertSegmented(string $text): void
{
    $sentences = $text === '' ? [] : array_column(SentenceSplitter::sentences($text), 1);
    $boundaries = graphemeBytesOf($text);

    foreach ([true, false] as $clauses) {
        $segmenter = new Segmenter($clauses, 'en');
        $segments = $segmenter->segment($text);
        assertSegmentsRebuild($text, $segments);

        $cuts = [];
        $byte = 0;

        foreach ($segments as $segment) {
            expect(mb_substr($text, $segment->start, $segment->end - $segment->start, 'UTF-8'))->toBe($segment->text);
            $cuts[] = $byte += strlen($segment->text);
        }

        expect(array_values(array_diff($cuts, $boundaries)))->toBe([])
            // The same text again gives the same segments.
            ->and($segmenter->segment($text))->toEqual($segments);

        // ICU can end a sentence inside a grapheme (a joiner after punctuation) or a placeholder (an opening bracket
        // counts as closing punctuation): there the two stay one segment.
        preg_match_all('/\[[A-Z][A-Z0-9_]{0,31}\]/', $text, $placeholders, PREG_OFFSET_CAPTURE);
        $inside = [];

        foreach ($placeholders[0] as [$placeholder, $start]) {
            $inside = [...$inside, ...range($start + 1, $start + strlen($placeholder) - 1)];
        }

        $ends = [];
        $byte = 0;

        foreach ($sentences as $sentence) {
            $byte += strlen($sentence);

            if ((in_array($byte, $boundaries, true) && ! in_array($byte, $inside, true)) || $byte === strlen($text)) {
                $ends[] = $byte;
            }
        }

        expect(array_values(array_diff($ends, $cuts)))->toBe([]);

        if (! $clauses) {
            expect($cuts)->toBe($ends);
        } elseif (array_filter($sentences, fn (string $sentence): bool => ! hasWord($sentence)) === []) {
            expect(array_filter($segments, fn (Segment $segment): bool => ! hasWord($segment->text)))->toBe([]);
        }
    }
}

/**
 * Runs the work and stops it if it takes longer than any linear pass could, so a slow rule fails instead of hanging.
 */
function withinSeconds(int $seconds, Closure $work): mixed
{
    $async = pcntl_async_signals();
    pcntl_async_signals(true);
    pcntl_signal(SIGALRM, fn () => throw new RuntimeException('The work took too long.'));
    pcntl_alarm($seconds);

    try {
        return $work();
    } finally {
        pcntl_alarm(0);
        pcntl_signal(SIGALRM, SIG_DFL);
        pcntl_async_signals($async);
    }
}

dataset('awkward texts', [
    'an emoji of several code points' => ["We love it \u{1F469}\u{200D}\u{1F469}\u{200D}\u{1F467}, really we do; but \u{1F44D}\u{1F3FD} it is dear."],
    'emoji flags and keycaps' => ["Sent to \u{1F1EB}\u{1F1F7}\u{1F1E9}\u{1F1EA} - rated 1\u{FE0F}\u{20E3}, not good, at all."],
    'combining marks' => ["Zoe\u{0308} said it broke, the cafe\u{0301} agreed; e\u{0301}clair was fine."],
    'a mark on white space' => ["It broke; \u{0301}then it worked, \u{0301}more or less - \u{0301}fine by me."],
    'curly quotes' => ["\u{201C}Never again,\u{201D} she said, and it\u{2019}s a shame. \u{2018}Nice\u{2019} box though it leaks."],
    'ellipses' => ["Well... it works, more or less\u{2026} but not today..."],
    'a question and an exclamation mark' => ['You call this service?! I waited two hours, nobody came!!! Why?!'],
    'CRLF line ends and blank lines' => ["Good food, bad seats;\r\nslow staff\r\n\r\nWould not return,\r\nnot ever.\n\n\n"],
    'non-breaking spaces' => ["Great\u{00A0}product,\u{00A0}terrible support\u{00A0}\u{2013}\u{00A0}never again;\u{202F}done."],
    'bracketed text' => ['The case (red, not blue) broke [see the photo; it is bad] {really - it did}.'],
    'a URL' => ['See https://example.test/a,b;c?x=1&y=2;z=3-4 - it is all there, every bit.'],
    'decimals and thousands' => ['It cost 1,000.50 euros, not 3.5; the fee was 0,75.'],
    'times and ranges' => ["Open 9:30 - 17:00, or so they say, 5\u{2013}10 minutes late \u{2014} always."],
    'HTML entities' => ['Fish &amp; chips, don&#39;t ask; &quot;nice&#x22; &lt;b&gt; - no thanks.'],
    'emoticons' => ['Great ;) really :-) loved it ;-) but the box :( - was torn ;P'],
    'placeholders' => ['Spoke to [PERSON], who mailed [EMAIL]; [IP_ADDRESS] - was blocked but [PERSON] fixed it.'],
    'right-to-left text' => ["\u{05D4}\u{05DE}\u{05D5}\u{05E6}\u{05E8} \u{05D8}\u{05D5}\u{05D1}, \u{05D4}\u{05E9}\u{05D9}\u{05E8}\u{05D5}\u{05EA} \u{05D2}\u{05E8}\u{05D5}\u{05E2}; \u{0627}\u{0644}\u{0645}\u{0646}\u{062A}\u{062C} \u{062C}\u{064A}\u{062F} - \u{200F}\u{0634}\u{0643}\u{0631}\u{0627}."],
    'leading and trailing white space' => ["  \t\n Good food, bad seats \u{00A0} \n "],
    'white space alone' => [" \t\r\n \u{00A0}\n"],
    'punctuation alone' => [", ; - \u{2014} ?! ..."],
    'no final full stop' => ['It works. Good food, bad seats'],
    'a list of short lines' => ["- good food\n- bad seats; slow\n- nice view, really quite nice"],
    'one letter' => ['a'],
    'a sentence end inside a grapheme' => ["Oh\u{203C}\u{200D}\u{1F469} okay. Fine"],
]);

it('keeps two sentences together where ICU ends one inside a placeholder', function (bool $clauses) {
    $text = 'It was done.[PERSON] came later';

    expect(SentenceSplitter::sentences($text)[0])->toBe([0, 'It was done.['])
        ->and(segmentTexts($text, $clauses))->toBe([$text]);
})->with([true, false]);

it('applies the clause rules across two sentences kept together', function () {
    expect(segmentTexts('It was done.[PERSON], very slow staff'))->toBe(['It was done.[PERSON], ', 'very slow staff']);
});

it('keeps two sentences together where ICU ends one inside a grapheme', function (bool $clauses) {
    $text = "Oh\u{203C}\u{200D}\u{1F469} okay";

    expect(SentenceSplitter::sentences($text))->toHaveCount(2)
        ->and(segmentTexts($text, $clauses))->toBe([$text]);
})->with([true, false]);

it('rebuilds the comment from its segments, cut between graphemes, sentences kept apart', function (string $text) {
    assertSegmented($text);
})->with('awkward texts');

it('holds the same for texts put together from awkward pieces', function () {
    $pieces = [
        'good', 'bad seats', 'but', 'Yet', 'and', 'or', '1', '9', 'well-made', "it\u{2019}s", '[PERSON]', '[YET]', '&amp;', '&#39;', ' ', ' ', ' ', "\u{00A0}", "\r\n",
        ', ', ',', '; ', ';', ' - ', '-', '--', "\u{2013}", " \u{2014} ", '. ', '...', '?! ', '(', ')', '"', "\u{0301}", "\u{200D}", "\u{1F469}\u{200D}\u{1F467}", "\u{1F1EB}\u{1F1F7}", "\u{05D8}\u{05D5}",
    ];
    // A fixed seed: the same texts on every run.
    $random = new Randomizer(new Mt19937(21));

    for ($round = 0; $round < 400; $round++) {
        $text = '';

        for ($piece = 0; $piece < 25; $piece++) {
            $text .= $pieces[$random->getInt(0, count($pieces) - 1)];
        }

        assertSegmented($text);
    }
});

it('gives no segments for an empty text', function () {
    expect((new Segmenter(true, 'en'))->segment(''))->toBe([])
        ->and((new Segmenter(false, 'en'))->segment(''))->toBe([]);
});

it('counts offsets in code points, with an ordinal from 0', function () {
    // The family emoji is five code points, the accented letter two.
    $text = "Nice \u{1F469}\u{200D}\u{1F469}\u{200D}\u{1F467} cafe\u{0301}, very slow staff. Bye.";

    expect((new Segmenter(true, 'en'))->segment($text))->toEqual([
        new Segment(0, 0, 18, "Nice \u{1F469}\u{200D}\u{1F469}\u{200D}\u{1F467} cafe\u{0301}, "),
        new Segment(1, 18, 35, 'very slow staff. '),
        new Segment(2, 35, 39, 'Bye.'),
    ]);
});

it('splits the example of the design in two', function () {
    expect(segmentTexts('Great product, terrible support'))->toBe(['Great product, ', 'terrible support']);
});

it('cuts before a contrast word', function (string $text, array $expected) {
    expect(segmentTexts($text))->toBe($expected);
})->with([
    'but' => ['The food was good but the service was slow.', ['The food was good ', 'but the service was slow.']],
    'however' => ['The food was good however the service was slow.', ['The food was good ', 'however the service was slow.']],
    'although' => ['The food was good although the service was slow.', ['The food was good ', 'although the service was slow.']],
    'though' => ['The food was good though the service was slow.', ['The food was good ', 'though the service was slow.']],
    'whereas' => ['The food was good whereas the service was slow.', ['The food was good ', 'whereas the service was slow.']],
    'yet' => ['The food was good yet the service was slow.', ['The food was good ', 'yet the service was slow.']],
    'in capitals' => ['Good BUT slow', ['Good ', 'BUT slow']],
    'after a comma' => ['Good, but slow', ['Good, ', 'but slow']],
    'twice' => ['Good but slow yet cheap', ['Good ', 'but slow ', 'yet cheap']],
    'one word on each side is enough' => ['Nice though dear', ['Nice ', 'though dear']],
    'after a semicolon and one word' => ['Slow; nice but dear', ['Slow; ', 'nice ', 'but dear']],
    'two in a row, before the first' => ['Good food but although slow it works', ['Good food ', 'but although slow it works']],
    'in another sense, a known limit' => ['I am not yet happy', ['I am not ', 'yet happy']],
]);

it('does not cut at a contrast word', function (string $text, array $expected) {
    expect(segmentTexts($text))->toBe($expected);
})->with([
    'at the start' => ['However slow it works.', ['However slow it works.']],
    'at the start, where only the comma cuts' => ['Although slow, it works', ['Although slow, ', 'it works']],
    'at the start after a quote' => ['"But it works"', ['"But it works"']],
    'at the end' => ['It has not arrived yet.', ['It has not arrived yet.']],
    'at the end of a clause before a semicolon' => ['It has not arrived yet; sad', ['It has not arrived yet; ', 'sad']],
    'at the end of a clause before a dash' => ['It has not arrived yet - sad', ['It has not arrived yet - ', 'sad']],
    'at the start of a clause' => ['It broke; but it works', ['It broke; ', 'but it works']],
    'two in a row at the start' => ['But although slow it works', ['But although slow it works']],
    'inside a longer word' => ['The butter is rebut thoughtful', ['The butter is rebut thoughtful']],
    'joined by a hyphen' => ['The all-but-new bag', ['The all-but-new bag']],
    'joined by an apostrophe' => ["The but\u{2019}s and yet's here", ["The but\u{2019}s and yet's here"]],
    'with a mark on it' => ["The but\u{0301} word", ["The but\u{0301} word"]],
]);

it('cuts after a semicolon', function (string $text, array $expected) {
    expect(segmentTexts($text))->toBe($expected);
})->with([
    'before white space' => ["It broke;  \t they fixed it.", ["It broke;  \t ", 'they fixed it.']],
    'before a letter' => ['It broke;they fixed it.', ['It broke;', 'they fixed it.']],
    'before a digit' => ['Late;2 days', ['Late;', '2 days']],
    'after an entity, at the next one' => ['Fish &amp; chips; cold peas', ['Fish &amp; chips; ', 'cold peas']],
    'one word on each side is enough' => ['Slow; dear', ['Slow; ', 'dear']],
]);

it('does not cut after a semicolon', function (string $text) {
    expect(segmentTexts($text))->toBe([$text]);
})->with([
    'a named entity' => ['Fish &amp; chips'],
    'a decimal entity' => ['Don&#39;t buy'],
    'a decimal entity with leading zeros' => ['Code &#00000065; then retry'],
    'a hexadecimal entity' => ['Don&#x27;t buy'],
    'an emoticon at the end' => ['Great ;)'],
    'an emoticon in the middle' => ['Great ;) thanks ;-) bye'],
    'at the end' => ['It broke; '],
    'no word before it' => ['; it broke'],
    'no word after it' => ['It broke; :('],
]);

it('cuts after a dash', function (string $text, array $expected) {
    expect(segmentTexts($text))->toBe($expected);
})->with([
    'an em dash with spaces' => ["Good value \u{2014} poor support", ["Good value \u{2014} ", 'poor support']],
    'an em dash without spaces' => ["Good value\u{2014}poor support", ["Good value\u{2014}", 'poor support']],
    'an en dash with spaces' => ["Good value \u{2013} poor support", ["Good value \u{2013} ", 'poor support']],
    'an en dash without spaces' => ["Good value\u{2013}poor support", ["Good value\u{2013}", 'poor support']],
    'a hyphen with spaces' => ['Good value - poor support', ['Good value - ', 'poor support']],
    'several hyphens with spaces' => ['Good value --- poor support', ['Good value --- ', 'poor support']],
    'several em dashes' => ["Good value\u{2014}\u{2014}poor support", ["Good value\u{2014}\u{2014}", 'poor support']],
    'a digit on one side only' => ['Paid 9 - too much', ['Paid 9 - ', 'too much']],
    'between numbers that are no digits' => ["Plan \u{2163}\u{2014}\u{2164} changed", ["Plan \u{2163}\u{2014}", "\u{2164} changed"]],
    'one word on each side is enough' => ['Slow - dear', ['Slow - ', 'dear']],
]);

it('does not cut at a dash', function (string $text) {
    expect(segmentTexts($text))->toBe([$text]);
})->with([
    'a hyphen inside a word' => ['A well-made bag'],
    'a hyphen with a space before it only' => ['Good value -poor support'],
    'a hyphen with a space after it only' => ['Good value- poor support'],
    'several hyphens without spaces' => ['Good value--poor support'],
    'an en dash between digits' => ["About 5\u{2013}10 days"],
    'an en dash between digits with spaces' => ["About 5 \u{2013} 10 days"],
    'an em dash between digits' => ["About 5\u{2014}10 days"],
    'a hyphen between digits with spaces' => ['Open 9 - 5 daily'],
    'several ranges in a row' => ["Set 1\u{2013}2\u{2013}3 won"],
    'no word before it' => ['- good value'],
    'no word after it' => ["Good value \u{2014} :("],
]);

it('cuts after a comma', function (string $text, array $expected) {
    expect(segmentTexts($text))->toBe($expected);
})->with([
    'two words on each side' => ['Good food, bad seats', ['Good food, ', 'bad seats']],
    'three clauses that are no list' => ['Good food, great staff, lovely view', ['Good food, ', 'great staff, ', 'lovely view']],
    'a list word after a single comma' => ['Good food, and great staff', ['Good food, ', 'and great staff']],
    'a list word before the last comma only' => ['Good food and drink, great staff, lovely view', ['Good food and drink, ', 'great staff, ', 'lovely view']],
    'words counted from the last cut, not the last comma' => ['Good food, nice, very tasty', ['Good food, nice, ', 'very tasty']],
    'words counted again after a cut' => ['Good food, bad seats, slow, rude staff', ['Good food, ', 'bad seats, slow, ', 'rude staff']],
    'in the clause after a semicolon' => ['Slow; good food, bad seats', ['Slow; ', 'good food, ', 'bad seats']],
    'a thousands separator is no comma' => ['Good food, paid 1,000 and more', ['Good food, ', 'paid 1,000 and more']],
]);

it('does not cut after a comma', function (string $text, array $expected) {
    expect(segmentTexts($text))->toBe($expected);
})->with([
    'one word before it' => ['Honestly, very good food', ['Honestly, very good food']],
    'one word after it' => ['Very good food, honestly', ['Very good food, honestly']],
    'one word before the next comma' => ['Good food, really, honestly', ['Good food, really, honestly']],
    'a thousands separator' => ['We paid 1,000 euros', ['We paid 1,000 euros']],
    'no white space after it' => ['Good food,bad seats', ['Good food,bad seats']],
    'one word before a comma without white space' => ['Good food, bad,seats today', ['Good food, bad,seats today']],
    'a list whose last comma has no white space' => ['Good food, great staff,and nice seats', ['Good food, great staff,and nice seats']],
    'a list that starts after a semicolon' => ['Warm welcome; , good food, and nice views', ['Warm welcome; ', ', good food, and nice views']],
    'a list with and' => ['Good food, great staff, and a nice view', ['Good food, great staff, and a nice view']],
    'a list with or in capitals' => ['Too slow, too loud OR, too dear, OR too far', ['Too slow, too loud OR, too dear, OR too far']],
    'a list word further on' => ['Good food, great staff, nice view and music', ['Good food, great staff, nice view and music']],
    'a list whose clause ends in a comma' => ['Red bags, blue hats, and green socks, but no shoes', ['Red bags, blue hats, and green socks, ', 'but no shoes']],
]);

it('takes a list in one clause for that clause only', function () {
    expect(segmentTexts('Red bags, blue hats, and green socks; good food, bad seats'))
        ->toBe(['Red bags, blue hats, and green socks; ', 'good food, ', 'bad seats']);
});

it('makes one cut between two words, by the first rule that asks for it', function () {
    expect(segmentTexts('It broke; :( - so sad'))->toBe(['It broke; ', ':( - so sad'])
        ->and(segmentTexts('It broke; (but it works)'))->toBe(['It broke; ', '(but it works)']);
});

it('never cuts inside a masked placeholder', function () {
    expect(segmentTexts('The driver [YET] was late'))->toBe(['The driver [YET] was late'])
        ->and(segmentTexts('Ask [PERSON] or [IP_ADDRESS] today'))->toBe(['Ask [PERSON] or [IP_ADDRESS] today'])
        // Beside one it cuts as anywhere else.
        ->and(segmentTexts('Ask [PERSON]; mail [EMAIL]'))->toBe(['Ask [PERSON]; ', 'mail [EMAIL]']);
});

it('makes no cut between white space and a mark on it', function (string $text) {
    expect(segmentTexts($text))->toBe([$text]);
})->with([
    'semicolon' => ["It broke; \u{0301}then it worked"],
    'dash' => ["It broke \u{2014} \u{0301}then it worked"],
    'comma' => ["It broke, \u{0301}then it worked"],
]);

it('gives exactly the sentences with the rules off', function () {
    $text = 'Good food, bad seats; slow but kind - really. Would I return? No, not yet I think';

    expect(segmentTexts($text, false))->toBe(['Good food, bad seats; slow but kind - really. ', 'Would I return? ', 'No, not yet I think'])
        ->and(segmentTexts($text, false))->toBe(array_column(SentenceSplitter::sentences($text), 1))
        ->and(segmentTexts($text))->toBe(['Good food, ', 'bad seats; ', 'slow ', 'but kind - ', 'really. ', 'Would I return? ', 'No, not ', 'yet I think']);
});

it('matches a language on its primary subtag, in any case', function (?string $language) {
    expect(segmentTexts('Good food, bad seats', true, $language))->toBe(['Good food, ', 'bad seats']);
})->with(['none' => [null], 'en' => ['en'], 'en-GB' => ['en-GB'], 'en_GB' => ['en_GB'], 'EN' => ['EN'], 'EN-gb-oed' => ['EN-gb-oed']]);

it('splits a language without a rule file into sentences only', function (string $language) {
    expect(segmentTexts('Good food, bad seats. Slow but kind', true, $language))->toBe(['Good food, bad seats. ', 'Slow but kind'])
        // As the default it is the same, and an English comment still has its rules.
        ->and(array_column((new Segmenter(true, $language))->segment('Slow but kind'), 'text'))->toBe(['Slow but kind'])
        ->and(array_column((new Segmenter(true, $language))->segment('Slow but kind', 'en'), 'text'))->toBe(['Slow ', 'but kind']);
})->with([
    'French' => ['fr'],
    'a longer code that starts the same' => ['eng'],
    'empty' => [''],
    'a path' => ['../en'],
    // From the folder of the rule files this one would reach the English file.
    'a path to a rule file' => ['../clauses/en'],
]);

it('is built from the configuration', function () {
    expect(config('segments'))->toBe(['clauses' => true, 'default_language' => 'en'])
        ->and(app(Segmenter::class)->segment('Slow but kind'))->toHaveCount(2);

    config(['segments.clauses' => false]);
    expect(app(Segmenter::class)->segment('Slow but kind'))->toHaveCount(1);

    config(['segments.clauses' => true, 'segments.default_language' => 'fr']);
    expect(app(Segmenter::class)->segment('Slow but kind'))->toHaveCount(1);
});

it('reads its two variables from the environment', function (string $clauses, bool $expected) {
    $_SERVER['SEGMENT_CLAUSES'] = $clauses;
    $_SERVER['SEGMENT_DEFAULT_LANGUAGE'] = 'fr';

    try {
        expect(require config_path('segments.php'))->toBe(['clauses' => $expected, 'default_language' => 'fr']);
    } finally {
        unset($_SERVER['SEGMENT_CLAUSES'], $_SERVER['SEGMENT_DEFAULT_LANGUAGE']);
    }
})->with([['false', false], ['0', false], ['off', false], ['true', true], ['1', true]]);

// The message and the trace with every frame's string arguments, and the type of any other.
function traceText(Throwable $e): string
{
    $parts = [$e->getMessage(), $e->getTraceAsString()];

    foreach ($e->getTrace() as $frame) {
        $arguments = $frame['args'] ?? [];
        array_walk_recursive($arguments, function (mixed $argument) use (&$parts): void {
            $parts[] = is_string($argument) ? $argument : get_debug_type($argument);
        });
    }

    return implode("\n", $parts);
}

// With the arguments of every frame in the trace, as a deployment may keep them.
function failureOf(Closure $work): RuntimeException
{
    $ignore = ini_set('zend.exception_ignore_args', '0');

    try {
        $work();
    } catch (RuntimeException $e) {
        return $e;
    } finally {
        ini_set('zend.exception_ignore_args', (string) $ignore);
    }

    test()->fail('Nothing was thrown.');
}

it('refuses a text that is not UTF-8, and its exception holds nothing of the text', function (bool $clauses) {
    $e = failureOf(fn () => (new Segmenter($clauses, 'en'))->segment("Planted-value but \xFF broken"));

    expect($e->getMessage())->toBe('The text to segment is not valid UTF-8.')
        ->and(traceText($e))->toContain('SensitiveParameterValue')
        ->and(traceText($e))->not->toContain('Planted');
})->with([true, false]);

it('throws when a regular expression fails, rather than returning part of a result', function () {
    // A process of its own: a pattern compiled earlier with the JIT keeps ignoring the backtrack limit.
    $script = 'require '.var_export(base_path('vendor/autoload.php'), true).';'
        .'try { (new App\\Segmentation\\Segmenter(true, "en"))->segment("Planted-value ".str_repeat("foobar, ", 20)); echo "returned"; }'
        .' catch (RuntimeException $e) { echo $e->getMessage(), "\\n", $e->getTraceAsString(), "\\n";'
        .' foreach ($e->getTrace() as $frame) { $arguments = $frame["args"] ?? [];'
        .' array_walk_recursive($arguments, function ($argument) { echo is_string($argument) ? $argument : get_debug_type($argument), "\\n"; }); } }';
    $process = proc_open(
        [PHP_BINARY, '-d', 'pcre.jit=0', '-d', 'pcre.backtrack_limit=1', '-d', 'zend.exception_ignore_args=0', '-r', $script],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        base_path(),
    );
    $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);

    expect($output)->toStartWith('A segment rule failed: ')
        ->and($output)->toContain('SensitiveParameterValue')
        ->and($output)->not->toContain('Planted')
        ->and($output)->not->toContain('returned');
});

// Each repeated to 100,000 characters.
dataset('hostile texts', [
    'commas' => [','],
    'commas and spaces' => [', '],
    'one-word items' => ['a, '],
    'two-word items' => ['a b, '],
    'hyphens' => ['-'],
    'hyphens and spaces' => ['- '],
    'hyphenated letters' => ['a-'],
    'em dashes' => ["\u{2014}"],
    'digits and dashes' => ["1 \u{2013} "],
    'spaces' => [' '],
    'one long word' => ['a'],
    'one long sentence' => ['the quick brown fox '],
    'contrast words' => ['but '],
    'semicolons' => ['; '],
    'ampersands' => ['&a'],
    'open brackets' => ['[A'],
    'placeholders' => ['[PERSON] '],
    'combining marks' => ["\u{0301}"],
    'full stops' => ['. '],
    'short sentences' => ['a b. '],
    'full stops with nothing to end' => ['1. , '],
    'line ends' => ["\r\n"],
    'joined emoji' => ["\u{1F469}\u{200D}"],
]);

function hostileText(string $unit): string
{
    return mb_substr(str_repeat($unit, intdiv(100000, mb_strlen($unit, 'UTF-8')) + 1), 0, 100000, 'UTF-8');
}

it('finishes on a hostile text of 100,000 characters', function (string $unit) {
    $text = hostileText($unit);
    // A linear pass takes about a second; one that grows with the square of the length takes many minutes.
    $segments = withinSeconds(30, fn (): array => (new Segmenter(true, 'en'))->segment($text));

    assertSegmentsRebuild($text, $segments);
})->with('hostile texts');

// Room for the largest result (50,000 segments for line ends, about 9.5 MiB) and little else, so an array per offset fails it.
const SEGMENTER_PEAK_BYTES = 12 * 1024 * 1024;

it('keeps its memory small on a hostile text of 100,000 characters', function (string $unit) {
    $text = hostileText($unit);
    $segmenter = new Segmenter(true, 'en');
    memory_reset_peak_usage();
    $before = memory_get_usage();
    $segments = withinSeconds(30, fn (): array => $segmenter->segment($text));
    $added = memory_get_peak_usage() - $before;

    expect($added)->toBeLessThan(SEGMENTER_PEAK_BYTES)
        ->and($segments)->not->toBe([]);
})->with('hostile texts');
