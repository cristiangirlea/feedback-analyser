<?php

use App\Masking\SentenceSplitter;
use App\Masking\UnsplittableText;

/*
 * Offsets are characters as PHP counts them in UTF-8: Unicode code points. An emoji made of
 * several code points, or a letter followed by a combining mark, counts as each of them; the
 * bridge counts its spans the same way.
 */

// The grapheme boundaries of a text in code points, as ICU finds them.
function graphemeBoundariesOf(string $text): array
{
    $iterator = IntlBreakIterator::createCharacterInstance('');
    $iterator->setText($text);
    $points = [];

    foreach ($iterator as $byte) {
        $points[] = mb_strlen(substr($text, 0, $byte), 'UTF-8');
    }

    return $points;
}

// Every piece within the limit, in order, starting where the one before ended, cut between graphemes, and together the text.
function assertPiecesOf(string $text, array $pieces, int $limit): void
{
    $joined = '';
    $boundaries = graphemeBoundariesOf($text);

    foreach ($pieces as [$offset, $piece]) {
        expect($offset)->toBe(mb_strlen($joined, 'UTF-8'))
            ->and($boundaries)->toContain($offset)
            ->and(mb_strlen($piece, 'UTF-8'))->toBeLessThanOrEqual($limit)
            ->and($piece)->not->toBe('');
        $joined .= $piece;
    }

    expect($joined)->toBe($text);
}

it('keeps a text within the limit whole, up to the limit itself', function () {
    $text = str_repeat('a', 20);

    expect((new SentenceSplitter(20))->split($text))->toBe([[0, $text, true]])
        ->and((new SentenceSplitter(20))->split('One. Two.'))->toBe([[0, 'One. Two.', true]]);
});

it('cuts a longer text at sentence boundaries and packs the sentences into pieces', function () {
    $text = 'The parcel came late. The box was wet. Support never wrote back! Would I order again? No.';
    $pieces = (new SentenceSplitter(40))->split($text);

    assertPiecesOf($text, $pieces, 40);
    expect(array_column($pieces, 1))->toBe(['The parcel came late. The box was wet. ', 'Support never wrote back! ', 'Would I order again? No.'])
        // Every cut is at a sentence boundary: no value can straddle one.
        ->and(array_column($pieces, 2))->toBe([true, true, true]);
});

it('cuts a sentence longer than the limit after the last white space within it', function () {
    $text = 'word word word word word word word.';
    $pieces = (new SentenceSplitter(12))->split($text);

    assertPiecesOf($text, $pieces, 12);
    expect(array_column($pieces, 1))->toBe(['word word ', 'word word ', 'word word ', 'word.'])
        // A cut inside a sentence is marked, so a window around it is masked too.
        ->and(array_column($pieces, 2))->toBe([false, false, false, true]);
});

it('cuts after white space only where that is a grapheme boundary, never between a space and its mark', function () {
    // A combining mark after a space belongs to the space's grapheme.
    $text = "a \u{0301}b";
    $pieces = (new SentenceSplitter(2))->split($text);

    assertPiecesOf($text, $pieces, 2);
    expect(array_column($pieces, 1))->toBe(['a', " \u{0301}", 'b'])
        ->and(array_column($pieces, 0))->toBe([0, 1, 3]);
});

it('refuses a grapheme longer than the limit rather than cutting inside it', function () {
    expect(fn () => (new SentenceSplitter(2))->split("a\u{0301}\u{0302}"))->toThrow(UnsplittableText::class)
        // Its message holds nothing of the text.
        ->and((new UnsplittableText)->getMessage())->not->toContain("\u{0301}");
});

it('gives the window around a cut: at most 256 code points on each side, between graphemes', function () {
    $splitter = new SentenceSplitter(8192);
    $text = str_repeat('x', 300).'-192.0.2.1'.str_repeat('y', 300);

    [$start, $window] = $splitter->window($text, 305);

    expect($start)->toBe(49)
        ->and(mb_strlen($window, 'UTF-8'))->toBe(512)
        ->and($window)->toContain('-192.0.2.1');

    // A mark is never left without its letter at either edge.
    $marked = str_repeat("e\u{0301}", 300);
    [$start, $window] = $splitter->window($marked, 300);

    expect($start % 2)->toBe(0)
        ->and(mb_strlen($window, 'UTF-8') % 2)->toBe(0)
        ->and(mb_strlen($window, 'UTF-8'))->toBeLessThanOrEqual(512)
        ->and(preg_match('/^\p{M}/u', $window))->toBe(0);

    // Near the ends of the text it stops there.
    expect($splitter->window('abcdef', 3))->toBe([0, 'abcdef']);
});

it('gives an empty window at a cut past the end of the text, and the whole text at or just past its end', function () {
    $splitter = new SentenceSplitter(8192);

    expect($splitter->window('abc', 260))->toBe([260, ''])
        ->and($splitter->window('abc', 3))->toBe([0, 'abc'])
        ->and($splitter->window('abc', 4))->toBe([0, 'abc'])
        ->and($splitter->windows('abc', [1, 260]))->toBe([[0, 'abc'], [260, '']]);
});

it('gives each of two texts of one length but other graphemes its own pieces and windows from one splitter', function () {
    // The same length in bytes and code points: a letter with a combining mark, or two letters, in a run cut between graphemes.
    $joined = 'She wrote. '.str_repeat("Zoe\u{0308}", 100).'. Done again.';
    $apart = 'She wrote. '.str_repeat("Zoe\u{00E9}", 100).'. Done again.';
    $read = function (SentenceSplitter $splitter, string $text): array {
        $pieces = $splitter->split($text);
        $cuts = array_values(array_map(fn (array $piece): int => $piece[0] + mb_strlen($piece[1], 'UTF-8'), array_filter($pieces, fn (array $piece): bool => ! $piece[2])));

        return [$pieces, $cuts, $splitter->windows($text, $cuts)];
    };
    $reused = new SentenceSplitter(39);
    $first = $read($reused, $joined);
    $second = $read($reused, $apart);

    expect([strlen($joined), mb_strlen($joined, 'UTF-8')])->toBe([strlen($apart), mb_strlen($apart, 'UTF-8')])
        ->and(graphemeBoundariesOf($joined))->not->toBe(graphemeBoundariesOf($apart))
        ->and($first)->toBe($read(new SentenceSplitter(39), $joined))
        ->and($second)->toBe($read(new SentenceSplitter(39), $apart))
        ->and($first[1])->not->toBe($second[1])
        // Each window of the first text again, after the second was read.
        ->and($reused->windows($joined, $first[1]))->toBe($first[2])
        ->and($reused->scans())->toBe(3);
});

it('cuts a run with no white space at the last whole grapheme, never between a letter and its mark', function () {
    // "e" with a combining acute accent: two code points, one grapheme.
    $accented = str_repeat("e\u{0301}", 6);
    $pieces = (new SentenceSplitter(5))->split($accented);

    assertPiecesOf($accented, $pieces, 5);
    foreach ($pieces as [, $piece]) {
        expect(preg_match('/^\p{M}/u', $piece))->toBe(0);
    }
    expect(array_column($pieces, 0))->toBe([0, 4, 8]);
});

it('counts offsets in code points of the text, with emoji and combining marks before a cut', function () {
    // A family emoji is five code points joined by zero-width joiners; "Zoë" here has a combining diaeresis.
    $family = "\u{1F469}\u{200D}\u{1F469}\u{200D}\u{1F467}";
    $first = "We love it {$family}. Zoe\u{0308} said so. ";
    $second = 'Write to ada@example.test today.';
    $text = $first.$second;
    $limit = mb_strlen($first, 'UTF-8') + 2;
    $pieces = (new SentenceSplitter($limit))->split($text);

    assertPiecesOf($text, $pieces, $limit);
    expect($pieces)->toHaveCount(2)
        ->and($pieces[1][0])->toBe(mb_strlen($first, 'UTF-8'))
        // 14 bytes more than characters: the emoji's code points are 4 bytes each (3 more each), the joiners 3 (2 more each), the mark 2 (1 more).
        ->and(strlen($first) - mb_strlen($first, 'UTF-8'))->toBe(3 * 3 + 2 * 2 + 1)
        ->and(mb_substr($text, $pieces[1][0] + mb_strpos($second, 'ada@', 0, 'UTF-8'), 17, 'UTF-8'))->toBe('ada@example.test ');
});

it('keeps a family emoji whole when a run without white space must be cut', function () {
    $family = "\u{1F469}\u{200D}\u{1F469}\u{200D}\u{1F467}";
    $text = str_repeat($family, 3);
    $pieces = (new SentenceSplitter(7))->split($text);

    assertPiecesOf($text, $pieces, 7);
    expect(array_column($pieces, 1))->toBe([$family, $family, $family]);
});

it('reads a text\'s graphemes once for its pieces and every window, and gives each window as the boundaries around its cut do', function () {
    // One sentence with marks and emoji, cut into many pieces inside it.
    $family = "\u{1F469}\u{200D}\u{1F469}\u{200D}\u{1F467}";
    $text = str_repeat("Zoe\u{0308} wrote {$family} again and ", 120).'stopped';
    $splitter = new SentenceSplitter(40);
    $pieces = $splitter->split($text);
    $cuts = array_map(fn (array $piece): int => $piece[0] + mb_strlen($piece[1], 'UTF-8'), array_filter($pieces, fn (array $piece): bool => ! $piece[2]));
    $windows = $splitter->windows($text, array_values($cuts));
    $boundaries = graphemeBoundariesOf($text);
    // The window by its definition: the farthest boundaries within 256 code points of the cut.
    $expected = array_map(function (int $cut) use ($boundaries, $text): array {
        $start = min([$cut, ...array_filter($boundaries, fn (int $b): bool => $b >= $cut - SentenceSplitter::WINDOW)]);
        $end = max([$cut, ...array_filter($boundaries, fn (int $b): bool => $b <= $cut + SentenceSplitter::WINDOW)]);

        return [$start, mb_substr($text, $start, $end - $start, 'UTF-8')];
    }, array_values($cuts));

    assertPiecesOf($text, $pieces, 40);
    expect(count($cuts))->toBeGreaterThan(80)
        ->and($windows)->toBe($expected)
        ->and($splitter->scans())->toBe(1);
});

it('refuses a limit below one character', function () {
    expect(fn () => new SentenceSplitter(0))->toThrow(InvalidArgumentException::class);
});

it('gives no sentence of the empty text, one at a time or as a list', function () {
    expect(iterator_to_array(SentenceSplitter::eachSentence('')))->toBe([])
        ->and(SentenceSplitter::sentences(''))->toBe([]);
});
