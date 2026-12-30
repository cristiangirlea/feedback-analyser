import assert from 'node:assert/strict';
import { test } from 'node:test';
import { callApi } from './api.ts';
import { destination, editProblem, groupCount, PROBLEMS, selectedGroups } from './theme-edits.ts';
import { excerpt, listing, publicDetail, publicPreview, publicTheme } from './theme-shapes.ts';

const raw = {
  id: 1, name: 'Late\u202e parcels', status: 'proposed', version: 3, named_by: 'model', member_count: 2,
  description: 'Late\u0000orders', keywords: [{ term: 'parcel', weight: 1 }], merged_into_id: null,
  exemplars: [{ id: 5, comment_id: 7, masked_text: 'Late' }],
  suggestions: [{ id: 6, kind: 'merge', theme_id: 2, other_theme_id: 1 }, { id: 7, kind: 'split', theme_id: 1, other_theme_id: null, parts: [[5], [6]] }],
};

test('theme responses keep only public fields and reject broken pages', () => {
  assert.deepEqual(publicDetail({ ...raw, private: 'secret' }), {
    id: 1, name: 'Late  parcels', status: 'proposed', version: 3, namedBy: 'model', count: 2,
    description: 'Late orders', keywords: ['parcel'], mergedInto: null,
    exemplars: [{ id: 5, commentId: 7, text: 'Late' }],
    suggestions: [{ id: 6, kind: 'merge', other: 2 }, { id: 7, kind: 'split', parts: [[5], [6]] }],
  });
  const meta = { total: 1, next_cursor: null };
  for (const change of [{ version: 0 }, { status: 'other' }, { member_count: -1 }, { named_by: 'other' }, { keywords: ['x'] }, { merged_into_id: 2 }]) {
    assert.equal(listing({ data: [raw, { ...raw, ...change }], meta: { ...meta, total: 2 } }, publicTheme), null);
  }
  assert.equal(listing({ data: [raw], meta: { ...meta, total: 0 } }, publicTheme), null);
  assert.equal(publicDetail({ ...raw, exemplars: [{}] }), null);
  assert.equal(publicDetail({ ...raw, suggestions: [{ ...raw.suggestions[0], theme_id: 3, other_theme_id: 4 }] }), null);
});

test('theme excerpts place comment spans by code point and hide ambiguous cuts', () => {
  const comment = {
    id: 7, sourceId: 1, importId: null, labels: [], commentedAt: null, rating: null, language: null,
    maskedText: '\u{1f61e} Late ##\u202e', spans: [{ start: 7, end: 9, label: 'PERSON' }],
  };
  const segment = { id: 3, commentId: 7, text: 'Late ##\u202e' };
  assert.deepEqual(excerpt(segment, comment), { text: 'Late ## ', spans: [{ start: 5, end: 7, label: 'PERSON' }] });
  assert.equal(excerpt(segment, { ...comment, maskedText: segment.text.repeat(2) }), null);
});

test('theme split selects only current whole groups and keeps both destination numbers', () => {
  const preview = publicPreview({ version: 3, groups: [[1, 2], [4], [5, 6]] })!;
  assert.deepEqual(selectedGroups(preview, 3, { group1: 'yes', group2: 'yes' }), [[4], [5, 6]]);
  assert.equal(selectedGroups(preview, 2, { group1: 'yes' }), 'stale_theme');
  assert.equal(selectedGroups(preview, 3, { group3: 'yes' }), 'invalid_groups');
  assert.equal(publicPreview({ version: 3, groups: [[1], [1]] }), null);
  assert.equal(publicPreview({ version: 3, groups: [[]] }), null);
  assert.equal(groupCount('5'), 5);
  assert.equal(groupCount('6'), null);
  assert.deepEqual(destination('2:3'), { into: 2, into_version: 3 });
  assert.equal(destination('2:3:4'), null);
});

test('theme refusals have distinct messages including the rename masking failure', async (t) => {
  const codes = ['stale_theme', 'theme_closed', 'not_proposed', 'invalid_status', 'invalid_id', 'invalid_name', 'masking_failed',
    'invalid_groups', 'duplicate_segment', 'no_embedding_model', 'same_theme', 'empty_merge', 'segment_moved', 'empty_remainder', 'rule_conflict'];
  for (const code of codes) {
    assert.equal(editProblem({ kind: 'rejected', status: 422, body: { code } }), code);
    assert.ok(PROBLEMS[code]?.endsWith('.'));
  }
  assert.equal(new Set(codes.map((code) => PROBLEMS[code])).size, codes.length);
  assert.match(PROBLEMS.stale_theme, /Nothing was changed/);
  assert.match(PROBLEMS.masking_failed, /Nothing was saved. Try again/);
  assert.equal(editProblem({ kind: 'rejected', status: 422, body: { code: 'toString' } }), 'unreachable');
  t.mock.method(globalThis, 'fetch', async () => Response.json({ code: 'masking_failed' }, { status: 503 }));
  assert.equal((await callApi('POST', '/rename', { rename: true })).kind, 'rejected');
  assert.equal((await callApi('GET', '/themes')).kind, 'unreachable');
  t.mock.restoreAll();
  t.mock.method(globalThis, 'fetch', async () => Response.json({ code: 'busy' }, { status: 503 }));
  assert.equal((await callApi('POST', '/rename', { rename: true })).kind, 'unreachable');
});
