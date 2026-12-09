<?php

/*
 * Stores synthetic comments for the web front end's end-to-end tests: already-masked text and
 * the spans of its masked parts, in code points of the masked text. It runs inside the app's
 * production image, through the application's own models and as the application's role:
 *
 *   docker exec -i <app container> php -- <workspace id> <source id> <source id> < seed_comments.php
 *   docker exec -i <app container> php -- bulk <workspace id> <source id> < seed_comments.php
 *
 * The second form stores 101 comments with the same two labels, one more than a search with label
 * filters looks through.
 *
 * Every text here is made up. One masked part is written as hashes rather than a placeholder,
 * so a test can tell that a label comes from the span and not from the text.
 */

use App\Models\Comment;
use App\Models\MaskSpan;
use App\Support\WorkspaceContext;
use Illuminate\Contracts\Console\Kernel;

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$bulk = ($argv[1] ?? '') === 'bulk';
[$workspace, $first, $second] = array_map(intval(...), array_slice($argv, $bulk ? 2 : 1, $bulk ? 2 : 3)) + [0, 0, 0];
if ($workspace < 1 || $first < 1 || (! $bulk && $second < 1)) {
    fwrite(STDERR, "usage: php -- <workspace id> <source id> <source id>, or php -- bulk <workspace id> <source id>\n");
    exit(2);
}

/**
 * The spans of the parts marked here as {LABEL:masked text}, in code points, and the text without the marks.
 *
 * @return array{string, list<array{int, int, string}>}
 */
function masked(string $marked): array
{
    $text = '';
    $spans = [];
    foreach (preg_split('/(\{[A-Z]+:[^}]*\})/u', $marked, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
        if (preg_match('/^\{([A-Z]+):([^}]*)\}$/u', $part, $match) === 1) {
            $start = mb_strlen($text);
            $text .= $match[2];
            $spans[] = [$start, mb_strlen($text), $match[1]];
        } else {
            $text .= $part;
        }
    }

    return [$text, $spans];
}

$comments = [
    [$first, 'The parcel came late and {PERSON:[PERSON]} did not answer.', '2026-11-03 10:00:00', 1, 'en', ['channel' => 'web']],
    [$first, 'Great fit, thank you {PERSON:[PERSON]}, write to {EMAIL:##########}.', '2026-11-10 10:00:00', 5, 'en', ['channel' => 'web']],
    [$first, "Zoe\u{0308} \u{1F61E} waited for the courier; call {PHONE:[PHONE]}.", '2026-11-20 10:00:00', 2, 'en', ['channel' => 'app']],
    [$second, 'Late delivery again, the depot kept it.', '2026-12-01 10:00:00', 2, 'en', []],
    [$second, 'Le colis est arrivé, merci {PERSON:[PERSON]}.', '2026-12-02 10:00:00', 4, 'fr', []],
    // Label columns that a filter must carry as values: one named like a number, one with a bracket.
    [$second, 'The refund came late, sadly.', '2026-12-03 10:00:00', 4, 'en', ['0' => 'zero', 'a]b' => 'odd']],
];

if ($bulk) {
    $comments = array_map(fn (int $n): array => [$first, "Umbrella number {$n} leaked.", '2026-11-05 10:00:00', 3, 'en', ['product' => 'Bulk', 'channel' => 'web']], range(1, 101));
}

$ids = app(WorkspaceContext::class)->run($workspace, function () use ($comments): array {
    $ids = [];
    foreach ($comments as [$source, $marked, $date, $rating, $language, $labels]) {
        [$text, $spans] = masked($marked);
        $comment = Comment::query()->create([
            'source_id' => $source,
            'masked_text' => $text,
            'dedup_key' => bin2hex(random_bytes(32)),
            'commented_at' => $date,
            'rating' => $rating,
            'language' => $language,
            'labels' => $labels,
        ]);
        foreach ($spans as [$start, $end, $label]) {
            // No original text behind a seeded comment: the original pair repeats the masked one.
            MaskSpan::query()->create(['comment_id' => $comment->id, 'original_start' => $start, 'original_end' => $end, 'masked_start' => $start, 'masked_end' => $end, 'label' => $label, 'rule' => 'e2e_seed']);
        }
        $ids[] = $comment->id;
    }

    return $ids;
});

echo implode(' ', $ids), PHP_EOL;
