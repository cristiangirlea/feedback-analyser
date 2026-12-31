import assert from 'node:assert/strict';
import { test } from 'node:test';
import { NO_FILTER, appliedQuery, commentsAddress, filterQuery, publicComment } from './comment-shapes.ts';

const API_COMMENT = {
  id: 4,
  source_id: 2,
  import_id: 9,
  masked_text: 'Late, says [PERSON].',
  spans: [{ start: 11, end: 19, label: 'PERSON' }],
  commented_at: '2026-11-02T09:00:00Z',
  rating: 1,
  language: 'en',
  labels: { product: 'Shoes', channel: 'web' },
  created_at: '2026-12-08T10:00:00Z',
};

test('a comment keeps its named fields only, labels in a fixed order', () => {
  assert.deepEqual(publicComment({ ...API_COMMENT, rule: 'x', score: 0.9 }), {
    id: 4,
    sourceId: 2,
    importId: 9,
    maskedText: 'Late, says [PERSON].',
    spans: [{ start: 11, end: 19, label: 'PERSON' }],
    commentedAt: '2026-11-02 09:00 UTC',
    rating: 1,
    language: 'en',
    labels: [
      ['channel', 'web'],
      ['product', 'Shoes'],
    ],
  });
  // PHP writes an empty object of labels as one; an empty list means the same.
  assert.deepEqual(publicComment({ ...API_COMMENT, labels: [] })?.labels, []);
  assert.deepEqual(publicComment({ ...API_COMMENT, labels: {} })?.labels, []);
});

test('a comment whose spans cannot be read is not shown at all, so no masked part is shown as text', () => {
  for (const spans of [null, {}, [{ start: '1', end: 2, label: 'X' }], [{ start: 1, end: -2, label: 'X' }], [{ start: 1, end: 2 }]]) {
    assert.equal(publicComment({ ...API_COMMENT, spans }), null, JSON.stringify(spans));
  }
  assert.equal(publicComment({ ...API_COMMENT, masked_text: null }), null);
  assert.equal(publicComment({ ...API_COMMENT, labels: ['x'] }), null);
});

const APPLIED = {
  q: 'late parcel',
  source: 2,
  import: 9,
  from: '2026-11-01',
  to: '2026-11-30',
  rating: -1,
  language: 'en',
  label: [
    { name: 'product', value: 'Shoes' },
    { name: 'sales channel', value: 'web shop' },
  ],
  sort: 'best_match',
  cursor: 'abc',
};

test('the query the API applied is read whole, and written back to the same query string', () => {
  const applied = appliedQuery(APPLIED);
  assert.deepEqual(applied, {
    filter: {
      q: 'late parcel',
      source: 2,
      import: 9,
      from: '2026-11-01',
      to: '2026-11-30',
      rating: -1,
      language: 'en',
      labels: [
        ['product', 'Shoes'],
        ['sales channel', 'web shop'],
      ],
    },
    searched: true,
    cursor: 'abc',
  });
  assert.equal(
    filterQuery(applied!.filter, applied!.cursor).toString(),
    'q=late+parcel&source=2&import=9&from=2026-11-01&to=2026-11-30&rating=-1&language=en&label%5B0%5D%5Bname%5D=product&label%5B0%5D%5Bvalue%5D=Shoes&label%5B1%5D%5Bname%5D=sales+channel&label%5B1%5D%5Bvalue%5D=web+shop&cursor=abc',
  );
  const none = { q: null, source: null, import: null, from: null, to: null, rating: null, language: null, label: [], sort: 'id', cursor: null };
  assert.deepEqual(appliedQuery(none), { filter: NO_FILTER, searched: false, cursor: null });
});

test('an applied query that is not as the API writes it is not read at all', () => {
  for (const change of [
    { sort: 'rank' },
    { label: {} },
    { label: [{ name: 'a' }] },
    { source: '2' },
    { source: 0 },
    { rating: 1.5 },
    { q: 3 },
    { q: '' },
    { cursor: 4 },
  ]) {
    assert.equal(appliedQuery({ ...APPLIED, ...change }), null, JSON.stringify(change));
  }
  const withoutFrom: Record<string, unknown> = { ...APPLIED };
  delete withoutFrom.from;
  assert.equal(appliedQuery(withoutFrom), null);
  assert.equal(appliedQuery(null), null);
});

test('any label column goes back to the API as itself, also one named like a number or holding brackets', () => {
  const filter = { ...NO_FILTER, labels: [['0', 'zero'], ['a]b', 'odd'], ['label[x]', '[y]']] as [string, string][] };
  assert.equal(
    filterQuery(filter).toString(),
    'label%5B0%5D%5Bname%5D=0&label%5B0%5D%5Bvalue%5D=zero&label%5B1%5D%5Bname%5D=a%5Db&label%5B1%5D%5Bvalue%5D=odd&label%5B2%5D%5Bname%5D=label%5Bx%5D&label%5B2%5D%5Bvalue%5D=%5By%5D',
  );
  // An object with a key like a number, as PHP writes the labels of a comment.
  assert.deepEqual(publicComment({ ...API_COMMENT, labels: { '0': 'zero', 'a]b': 'odd' } })?.labels, [
    ['0', 'zero'],
    ['a]b', 'odd'],
  ]);
});

test('a list address names its workspace', () => {
  assert.equal(commentsAddress(4, NO_FILTER), '/comments?workspace=4');
  assert.equal(commentsAddress(4, { ...NO_FILTER, source: 2 }, 'c'), '/comments?workspace=4&source=2&cursor=c');
});

test('applied theme filters include unassigned sentiment and exclude search words', () => {
  const query = { ...APPLIED, q: null, sort: 'id' };
  assert.equal(appliedQuery({ ...query, theme: 'none' })?.filter.theme, 'none');
  for (const theme of ['none', 7]) {
    const filter = appliedQuery({ ...query, theme, theme_sentiment: 'mixed' })?.filter;
    assert.equal(filter?.theme, theme);
    assert.equal(filter?.themeSentiment, 'mixed');
  }
  assert.equal(appliedQuery({ ...query, theme: 7, q: 'late' }), null);
  assert.equal(appliedQuery({ ...query, theme_sentiment: 'negative' }), null);
});

test('malformed theme ranges refuse the comment', () => {
  for (const theme_ranges of [[{ start: 3, end: 2 }], [{ start: 1, end: 21 }], { start: 1, end: 3 }]) {
    assert.equal(publicComment({ ...API_COMMENT, theme_ranges }), null);
  }
});
