import assert from 'node:assert/strict';
import { test } from 'node:test';
import { NO_FILTER } from './comment-shapes.ts';
import { formOf, sentForm } from './sent-filter.ts';

const EMPTY = formOf(NO_FILTER);

test('the form is refilled with what the page\'s own form sent, the refused value included', () => {
  const sent = 'workspace=3&q=late+parcel&source=7&from=2026-11-01&to=&rating=-2&language=en%21&import=9'
    + '&label%5B0%5D%5Bname%5D=channel&label%5B0%5D%5Bvalue%5D=web+shop&label%5B1%5D%5Bname%5D=a%5Db&label%5B1%5D%5Bvalue%5D=x';
  assert.deepEqual(sentForm(sent), {
    q: 'late parcel',
    source: '7',
    import: '9',
    from: '2026-11-01',
    to: '',
    rating: '-2',
    language: 'en!',
    labels: [['channel', 'web shop'], ['a]b', 'x']],
  });
});

test('a rating keeps any number the browser\'s number control submits, however long', () => {
  for (const rating of ['100000', '-100000', '1'.repeat(40), '007', '1.5', '1e5', '1E+2', '-2e-3']) {
    assert.equal(sentForm(`rating=${encodeURIComponent(rating)}&source=7`).rating, rating, rating);
  }
});

test('a field the form would not send that way is left out, and the rest kept', () => {
  const kept = '&source=7';
  for (const [sent, field] of [
    ['q=late&q=parcel', 'q'],
    ['q=late%FF', 'q'],
    ['q=a%0Ab', 'q'],
    [`q=${'a'.repeat(1001)}`, 'q'],
    ['language', 'language'],
    [`language=${'e'.repeat(36)}`, 'language'],
    ['rating=%2B1', 'rating'],
    ['rating=1.', 'rating'],
    ['rating=.5', 'rating'],
    ['rating=0x10', 'rating'],
    ['rating=Infinity', 'rating'],
    ['rating=1e', 'rating'],
    ['from=1%2F11%2F2026', 'from'],
    ['import=', 'import'],
  ] as const) {
    const form = sentForm(`${sent}${kept}`);
    assert.equal(form[field], '', sent);
    assert.equal(form.source, '7', sent);
  }
});

test('labels are kept only as the form writes them: numbered from 0, each with a name and a value, at most five', () => {
  const pair = (n: number | string, name: string, value = 'v') => `label%5B${n}%5D%5Bname%5D=${name}&label%5B${n}%5D%5Bvalue%5D=${value}`;
  assert.deepEqual(sentForm([0, 1, 2, 3, 4].map((n) => pair(n, `c${n}`)).join('&')).labels.length, 5);
  for (const sent of [
    [0, 1, 2, 3, 4, 5].map((n) => pair(n, `c${n}`)).join('&'),
    pair(1, 'channel'),
    `${pair(0, 'channel')}&${pair(2, 'product')}`,
    `${pair(0, 'channel')}&${pair(1, 'channel')}`,
    `${pair(0, 'channel')}&label%5B0%5D%5Bvalue%5D=again`,
    'label%5B0%5D%5Bname%5D=channel',
    pair('01', 'channel'),
    pair('', 'channel'),
    pair(0, 'channel', ''),
    `${pair(0, 'channel')}&label%5Bchannel%5D=web`,
  ]) {
    assert.deepEqual(sentForm(`${sent}&rating=2`), { ...EMPTY, rating: '2' }, sent);
  }
});

test('a page\'s own form values come from the applied filter', () => {
  assert.deepEqual(formOf({ ...NO_FILTER, source: 7, rating: 0, labels: [['channel', 'web']] }), {
    ...EMPTY,
    source: '7',
    rating: '0',
    labels: [['channel', 'web']],
  });
});

test('a refused form keeps a valid theme without search words', () => {
  assert.deepEqual(sentForm('theme=7&theme_sentiment=mixed&from=bad'), { ...EMPTY, theme: '7', themeSentiment: 'mixed' });
  assert.deepEqual(sentForm('theme=7&q=late'), { ...EMPTY, q: 'late' });
  assert.deepEqual(sentForm('theme=01&theme_sentiment=mixed'), EMPTY);
  assert.deepEqual(sentForm('theme=none&theme_sentiment=negative'), { ...EMPTY, theme: 'none', themeSentiment: 'negative' });
});
