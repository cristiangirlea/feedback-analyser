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
