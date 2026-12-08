import assert from 'node:assert/strict';
import { test } from 'node:test';
import { NO_FILTER, commentsAddress, filterFromAddress, filterQuery, publicComment, unreadableField, workspaceFromAddress } from './comment-shapes.ts';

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
    'label[0][name]': 'product',
    'label[0][value]': 'Shoes',
    'label[1][name]': 'sales channel',
    'label[1][value]': 'web shop',
  });
  assert.deepEqual(filter, {
    q: ' late parcel ',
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
  const address = commentsAddress(7, filter, 'abc');
  const read = Object.fromEntries(new URL(address, 'http://site.invalid').searchParams);
  assert.deepEqual(filterFromAddress(read), filter);
  assert.equal(workspaceFromAddress(read), 7);
  assert.equal(filterQuery(filter, 'abc').get('cursor'), 'abc');
  assert.equal(filterQuery(filter).get('label[1][name]'), 'sales channel');
});

test('any label column goes to the API and back, also one named like a number or holding brackets', () => {
  const filter = { ...NO_FILTER, labels: [['0', 'zero'], ['a]b', 'odd'], ['label[x]', '[y]']] as [string, string][] };
  const address = commentsAddress(3, filter);
  assert.deepEqual(filterFromAddress(Object.fromEntries(new URL(address, 'http://site.invalid').searchParams)), filter);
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
  assert.equal(workspaceFromAddress({ workspace: '12' }), 12);
  assert.equal(workspaceFromAddress({}), null);
  assert.equal(unreadableField({ workspace: 'mine' }), 'workspace');
  assert.equal(unreadableField({ workspace: '12' }), null);
});

test('what cannot be read from the address is left out of the filter, and named', () => {
  assert.equal(unreadableField({ source: 'web' }), 'source');
  assert.equal(unreadableField({ rating: '1.5' }), 'rating');
  assert.equal(unreadableField({ from: '2026-11-01', to: 'later' }), 'to');
  assert.equal(unreadableField({ label: 'x' }), 'label');
  // The form the list used before, a value without its name, and one column twice.
  assert.equal(unreadableField({ 'label[product]': 'Shoes' }), 'label');
  assert.equal(unreadableField({ 'label[0][value]': 'Shoes' }), 'label');
  assert.equal(unreadableField({ 'label[0][name]': 'a', 'label[0][value]': '1', 'label[1][name]': 'a', 'label[1][value]': '2' }), 'label');
  assert.equal(unreadableField({ source: '2', from: '2026-11-01', 'label[0][name]': 'product', 'label[0][value]': 'Shoes', q: 'late' }), null);
  // An empty field of the form is no filter at all.
  assert.equal(unreadableField({ source: '', rating: '', q: '' }), null);

  assert.deepEqual(filterFromAddress({ source: 'web', import: '0', from: '1 May', rating: 'good', q: '' }), NO_FILTER);
  const many = Object.fromEntries(Array.from({ length: 8 }, (_, i) => [[`label[${i}][name]`, `c${i}`], [`label[${i}][value]`, 'v']]).flat());
  assert.equal(filterFromAddress(many).labels.length, 5);
  assert.equal(unreadableField(many), 'label');
});

test('a link that writes one pair twice is not read, and no pair is lost to another', () => {
  // Two spellings of one index would be one pair here and two in the API.
  const twoSpellings = { 'label[0][name]': 'product', 'label[0][value]': 'Bags', 'label[00][name]': 'channel', 'label[00][value]': 'web' };
  assert.equal(unreadableField(twoSpellings), 'label');
  assert.deepEqual(filterFromAddress(twoSpellings).labels, [['product', 'Bags']]);
  // A name given twice for one index.
  assert.equal(unreadableField({ 'label[0][name]': ['product', 'channel'], 'label[0][value]': 'web' }), 'label');
  assert.deepEqual(filterFromAddress({ 'label[0][name]': ['product', 'channel'], 'label[0][value]': 'web' }).labels, []);
  // Indices keep their own pairs, in the order of their numbers.
  assert.deepEqual(filterFromAddress({ 'label[10][name]': 'b', 'label[10][value]': '2', 'label[9][name]': 'a', 'label[9][value]': '1' }).labels, [['a', '1'], ['b', '2']]);
});

test('search words go to the API exactly as sent, so it validates what was written', () => {
  // 1,001 characters: the API refuses them, so the page must not trim them down to a search it would run.
  const padded = `${' '.repeat(997)}late`;
  assert.equal(filterFromAddress({ q: padded }).q, padded);
  assert.equal(unreadableField({ q: padded }), null);
  assert.equal(filterQuery(filterFromAddress({ q: padded })).get('q'), padded);
  assert.equal(filterFromAddress({ q: '   ' }).q, '   ');
  // Only words no UTF-8 can carry are refused here: a half of a surrogate pair.
  assert.equal(unreadableField({ q: 'late\uD800' }), 'q');
  assert.equal(unreadableField({ q: '\uDC00late' }), 'q');
  assert.equal(unreadableField({ q: 'late \u{1F61E}' }), null);
});

test('label indices are read as the API reads them: any canonical number within its range', () => {
  assert.deepEqual(filterFromAddress({ 'label[100][name]': 'product', 'label[100][value]': 'Bags' }).labels, [['product', 'Bags']]);
  assert.equal(unreadableField({ 'label[100][name]': 'product', 'label[100][value]': 'Bags' }), null);
  const highest = '9223372036854775807';
  assert.equal(unreadableField({ [`label[${highest}][name]`]: 'product', [`label[${highest}][value]`]: 'Bags' }), null);
  // Ordered by their numbers, held as text: shorter first, then by digits.
  const ordered = { 'label[100][name]': 'c', 'label[100][value]': '3', 'label[9][name]': 'a', 'label[9][value]': '1', [`label[${highest}][name]`]: 'd', [`label[${highest}][value]`]: '4', 'label[10][name]': 'b', 'label[10][value]': '2' };
  assert.deepEqual(filterFromAddress(ordered).labels, [['a', '1'], ['b', '2'], ['c', '3'], ['d', '4']]);
  // A leading zero, a sign or a number PHP would key as text: the API refuses each, and so does the page.
  for (const index of ['01', '00', '-1', '+1', '9223372036854775808', '10000000000000000000']) {
    assert.equal(unreadableField({ [`label[${index}][name]`]: 'product', [`label[${index}][value]`]: 'Bags' }), 'label', index);
    assert.deepEqual(filterFromAddress({ [`label[${index}][name]`]: 'product', [`label[${index}][value]`]: 'Bags' }).labels, [], index);
  }
  // Six pairs are one more than either side takes, wherever their indices are.
  const six = Object.fromEntries(Array.from({ length: 6 }, (_, i) => [[`label[${i * 100}][name]`, `c${i}`], [`label[${i * 100}][value]`, 'v']]).flat());
  assert.equal(unreadableField(six), 'label');
});

test('a label name and value go to the API exactly as sent, so it validates what was written', () => {
  const sent = { 'label[0][name]': ' product', 'label[0][value]': 'Bags\u0000' };
  assert.deepEqual(filterFromAddress(sent).labels, [[' product', 'Bags\u0000']]);
  assert.equal(unreadableField(sent), null);
  const query = filterQuery(filterFromAddress(sent));
  assert.equal(query.get('label[0][name]'), ' product');
  assert.equal(query.get('label[0][value]'), 'Bags\u0000');
  // An empty part is still no part.
  assert.equal(unreadableField({ 'label[0][name]': '', 'label[0][value]': 'Bags' }), 'label');
});
