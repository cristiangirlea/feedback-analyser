<?php

use App\Masking\SentenceSplitter;

/*
 * Offsets are characters as PHP counts them in UTF-8: Unicode code points. An emoji made of
 * several code points, or a letter followed by a combining mark, counts as each of them; the
 * bridge counts its spans the same way.
 */

// Every piece within the limit, in order, starting where the one before ended, and together the text.
function assertPiecesOf(string $text, array $pieces, int $limit): void
{
    $joined = '';

    foreach ($pieces as [$offset, $piece]) {
        expect($offset)->toBe(mb_strlen($joined, 'UTF-8'))
            ->and(mb_strlen($piece, 'UTF-8'))->toBeLessThanOrEqual($limit)
            ->and($piece)->not->toBe('');
        $joined .= $piece;
    }

    expect($joined)->toBe($text);
}

it('keeps a text within the limit whole, up to the limit itself', function () {
    $text = str_repeat('a', 20);

    expect((new SentenceSplitter(20))->split($text))->toBe([[0, $text]])
        ->and((new SentenceSplitter(20))->split('One. Two.'))->toBe([[0, 'One. Two.']]);
});

it('cuts a longer text at sentence boundaries and packs the sentences into pieces', function () {
    $text = 'The parcel came late. The box was wet. Support never wrote back! Would I order again? No.';
    $pieces = (new SentenceSplitter(40))->split($text);

    assertPiecesOf($text, $pieces, 40);
    expect(array_column($pieces, 1))->toBe(['The parcel came late. The box was wet. ', 'Support never wrote back! ', 'Would I order again? No.']);
});

it('cuts a sentence longer than the limit after the last white space within it', function () {
    $text = 'word word word word word word word.';
    $pieces = (new SentenceSplitter(12))->split($text);

    assertPiecesOf($text, $pieces, 12);
    expect(array_column($pieces, 1))->toBe(['word word ', 'word word ', 'word word ', 'word.']);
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

it('refuses a limit below one character', function () {
    expect(fn () => new SentenceSplitter(0))->toThrow(InvalidArgumentException::class);
});
