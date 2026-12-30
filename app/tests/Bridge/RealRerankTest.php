<?php

use App\Search\BridgeReranker;
use Citable\Retrieval\Rerank\Candidate;
use Citable\Retrieval\Rerank\RerankScore;

/*
 * Against the real bridge worker with its models, as RealBridgeTest: run by
 * `CHECK_BRIDGE=1 bash scripts/check_app.sh`. The comments are invented.
 */

beforeEach(function () {
    if ((string) getenv('BRIDGE_URL') === '' || (string) getenv('BRIDGE_TOKEN') === '') {
        throw new RuntimeException('These tests need a bridge worker and its models: set BRIDGE_URL and BRIDGE_TOKEN, or run CHECK_BRIDGE=1 bash scripts/check_app.sh.');
    }
});

it('ranks the comments that answer the question first, over as many as a search sends', function () {
    $answers = [
        42 => 'The parcel came nine days late and nobody told me why it was held up.',
        87 => 'Delivery took two weeks longer than promised, which spoiled the birthday.',
    ];
    $others = [
        'The colour of the jacket is exactly as shown in the pictures.',
        'Support answered my question about the invoice within an hour.',
        'I could not find the size chart on the product page.',
        'The new menu in the app is easier to read than the old one.',
        'Please add a way to pay by bank transfer at the checkout.',
    ];
    // The number of rows a fused search hands on, at the length of an ordinary comment.
    $candidates = array_map(fn (int $key): Candidate => new Candidate($key, $answers[$key]
        ?? $others[$key % 5].' '.$others[($key + 1) % 5].' '.$others[($key + 2) % 5]." Order {$key}."), range(1, 100));

    $started = microtime(true);
    $answer = app(BridgeReranker::class)->rerank('Why was my delivery late?', $candidates, 120_000);
    $seconds = microtime(true) - $started;

    $scores = $answer->scores;
    usort($scores, fn (RerankScore $one, RerankScore $other): int => $other->score <=> $one->score);
    fwrite(STDERR, sprintf("\nreal bridge: %d comments reranked in %.1f s by %s; best: %s\n", count($scores), $seconds, $answer->reranker,
        implode(', ', array_map(fn (RerankScore $score): string => sprintf('%s (%.4f)', $score->key, $score->score), array_slice($scores, 0, 4)))));

    $first = array_map(fn (RerankScore $score): int|string => $score->key, array_slice($scores, 0, 2));
    sort($first);
    expect($first)->toBe([42, 87])
        ->and($scores)->toHaveCount(100)
        ->and($answer->reranker)->not->toBe('');
})->group('bridge');
