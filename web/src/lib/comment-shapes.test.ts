import assert from 'node:assert/strict';
import { test } from 'node:test';
import { NO_FILTER, commentsAddress, filterFromAddress, filterQuery, publicComment, unreadableField } from './comment-shapes.ts';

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

test('the filter goes from the address to the API and back unchanged', () => {
  const filter = filterFromAddress({
    q: ' late parcel ',
    source: '2',
    import: '9',
    from: '2026-11-01',
    to: '2026-11-30',
    rating: '-1',
    language: 'en',
    'label[product]': 'Shoes',
    'label[sales channel]': 'web shop',
  });
  assert.deepEqual(filter, {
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
  });
  const address = commentsAddress(filter, 'abc');
  const again = filterFromAddress(Object.fromEntries(new URL(address, 'http://site.invalid').searchParams));
  assert.deepEqual(again, filter);
  assert.equal(filterQuery(filter, 'abc').get('cursor'), 'abc');
});

test('what cannot be read from the address is left out of the filter, and named', () => {
  assert.equal(unreadableField({ source: 'web' }), 'source');
  assert.equal(unreadableField({ rating: '1.5' }), 'rating');
  assert.equal(unreadableField({ from: '2026-11-01', to: 'later' }), 'to');
  assert.equal(unreadableField({ label: 'x' }), 'label');
  assert.equal(unreadableField({ source: '2', from: '2026-11-01', 'label[product]': 'Shoes', q: 'late' }), null);
  // An empty field of the form is no filter at all.
  assert.equal(unreadableField({ source: '', rating: '', q: '' }), null);

  assert.deepEqual(filterFromAddress({ source: 'web', import: '0', from: '1 May', rating: 'good', q: '   ' }), NO_FILTER);
  assert.equal(commentsAddress(NO_FILTER), '/comments');
  const many = Object.fromEntries(Array.from({ length: 8 }, (_, i) => [`label[c${i}]`, 'v']));
  assert.equal(filterFromAddress(many).labels.length, 5);
});
