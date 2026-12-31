import assert from 'node:assert/strict';
import { test } from 'node:test';
import { negativeShare, trendText } from './board.ts';

test('a negative share reserves zero and one hundred for exact counts', () => {
  const share = (negative: number, mentions: number) => negativeShare({ mentions, negative, mixed: 0 });
  assert.equal(share(0, 0), '–');
  assert.equal(share(0, 1), '0%');
  assert.equal(share(1, 1000), '<1%');
  assert.equal(share(999, 1000), '>99%');
  assert.equal(share(1, 1), '100%');
  assert.equal(share(2, 3), '67%');
});

test('the flat range includes both ends before rounding the trend', () => {
  assert.deepEqual([0.89, 0.9, 1.1, 1.11, 'new', null].map((value) => trendText(value as number | 'new' | null)),
    ['down 0.9x', 'flat', 'flat', 'up 1.1x', 'new', 'not enough data']);
});

test('a tiny ratio differs from an empty week', () => {
  assert.equal(trendText(0), 'none that week');
  assert.equal(trendText(0.01), 'down below 0.1x');
  assert.equal(trendText(0.1), 'down 0.1x');
});
