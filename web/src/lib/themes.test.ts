import assert from 'node:assert/strict';
import { test } from 'node:test';
import { callApi } from './api.ts';
import { destination, editProblem, fingerprint, groupCount, hasDestinations, PROBLEMS, selectedGroups } from './theme-edits.ts';
import { listing, publicSegment, publicDetail, publicPreview, publicTheme } from './theme-shapes.ts';

const raw = {
  id: 1, name: 'Late\u202e parcels', status: 'proposed', version: 3, named_by: 'model', member_count: 2,
  description: 'Late\u0000orders', keywords: [{ term: 'parcel', weight: 1 }], merged_into_id: null,
  exemplars: [{ id: 5, comment_id: 7, masked_text: 'Late', spans: [] }],
  suggestions: [{ id: 6, kind: 'merge', other: { id: 2, name: 'Post', member_count: 7, status: 'active', version: 1 } }, { id: 7, kind: 'split' }],
};

test('theme responses keep only public fields and reject broken pages', () => {
  assert.deepEqual(publicDetail({ ...raw, private: 'secret' }), {
    id: 1, name: 'Late  parcels', status: 'proposed', version: 3, namedBy: 'model', count: 2,
    description: 'Late orders', keywords: ['parcel'], mergedInto: null,
    exemplars: [{ id: 5, commentId: 7, text: 'Late', spans: [] }],
    suggestions: [{ id: 6, kind: 'merge', other: { id: 2, name: 'Post', count: 7, status: 'active', version: 1 } }, { id: 7, kind: 'split' }],
  });
  const meta = { total: 1, next_cursor: null };
  for (const change of [{ version: 0 }, { status: 'other' }, { member_count: -1 }, { named_by: 'other' }, { keywords: ['x'] }, { merged_into_id: 2 }]) {
    assert.equal(listing({ data: [raw, { ...raw, ...change }], meta: { ...meta, total: 2 } }, publicTheme), null);
  }
  assert.equal(listing({ data: [raw], meta: { ...meta, total: 0 } }, publicTheme), null);
  assert.equal(publicDetail({ ...raw, exemplars: [{}] }), null);
  assert.equal(publicDetail({ ...raw, suggestions: [{ ...raw.suggestions[0], other: { id: 1 } }] }), null);
});

test('theme segments use relative spans and reject unreadable masks', () => {
  const segment = { id: 3, comment_id: 7, masked_text: '😀##\u202e', spans: [{ start: 1, end: 3, label: 'PERSON', original_start: 12 }] };
  assert.deepEqual(publicSegment(segment), {
    id: 3, commentId: 7, text: '😀## ', spans: [{ start: 1, end: 3, label: 'PERSON' }],
  });
  assert.equal(publicSegment({ ...segment, spans: null }), null);
  assert.equal(publicSegment({ ...segment, spans: [{ start: 1, end: 5, label: 'EMAIL' }] }), null);
});

function group(ids: number[]) {
  return { ids, count: ids.length, examples: ids.slice(0, 3).map((id) => ({ ...raw.exemplars[0], id })) };
}

test('split ticks follow the same members when the version stays put', () => {
  const preview = publicPreview({ version: 3, part_count: 3, groups: [group([1, 2]), group([4]), group([10, 5])] })!;
  const tick = { ['group-' + fingerprint([5, 10])]: 'yes' };
  assert.equal(fingerprint([10, 5]), fingerprint([5, 10]));
  assert.deepEqual(selectedGroups(preview, 3, tick), [[10, 5]]);
  assert.equal(selectedGroups(preview, 3, { ...tick, ['group-' + fingerprint([1, 3])]: 'yes' }), 'stale_theme');
  assert.equal(selectedGroups(preview, 3, { ['group-' + fingerprint([5])]: 'yes' }), 'stale_theme');
  assert.equal(selectedGroups(preview, 2, tick), 'stale_theme');
  assert.equal(selectedGroups(preview, 3, {}), 'invalid_groups');
});

test('an empty destination page keeps the form when there is a next page', () => {
  assert.equal(hasDestinations([], [{ status: 'active', cursor: 'next' }]), true);
  assert.equal(hasDestinations([], []), false);
});

test('split previews require a count consistent with the first five parts', () => {
  const groups = [1, 2, 3, 4, 5].map((id) => group([id]));
  assert.equal(publicPreview({ version: 3, part_count: 7, groups })?.partCount, 7);
  for (const part_count of [undefined, '7', 4, 5.5]) {
    assert.equal(publicPreview({ version: 3, part_count, groups }), null);
  }
  assert.equal(publicPreview({ version: 3, part_count: 7, groups: groups.slice(0, 4) }), null);
});

test('split responses require distinct members and matching examples', () => {
  assert.equal(publicPreview({ version: 3, part_count: 2, groups: [group([1]), group([1])] }), null);
  assert.equal(publicPreview({ version: 3, part_count: 1, groups: [group([])] }), null);
  assert.equal(publicPreview({ version: 3, part_count: 1, groups: [{ ...group([1]), count: 2 }] }), null);
  assert.equal(publicPreview({ version: 3, part_count: 1, groups: [{ ...group([1]), examples: group([2]).examples }] }), null);
  assert.equal(groupCount('5'), 5);
  assert.equal(groupCount('6'), null);
  assert.deepEqual(destination('2:3'), { into: 2, into_version: 3 });
  assert.equal(destination('2:3:4'), null);
});

test('theme refusals have distinct messages including the rename masking failure', async (t) => {
  const codes = ['stale_theme', 'theme_closed', 'not_proposed', 'invalid_status', 'invalid_id', 'invalid_name', 'masking_failed',
    'invalid_groups', 'duplicate_segment', 'no_embedding_model', 'same_theme', 'empty_merge', 'empty_remainder'];
  for (const code of codes) {
    assert.equal(editProblem({ kind: 'rejected', status: 422, body: { code } }), code);
    assert.ok(PROBLEMS[code]?.endsWith('.'));
  }
  assert.equal(new Set(codes.map((code) => PROBLEMS[code])).size, codes.length);
  assert.equal(editProblem({ kind: 'rejected', status: 404, body: {} }), 'stale_theme');
  assert.equal(editProblem({ kind: 'rejected', status: 409, body: { code: 'segment_moved' } }), 'stale_theme');
  assert.match(PROBLEMS.stale_theme, /Nothing was changed/);
  assert.match(PROBLEMS.masking_failed, /Nothing was saved. Enter the name again/);
  assert.equal(editProblem({ kind: 'rejected', status: 422, body: { code: 'toString' } }), 'unreachable');
  t.mock.method(globalThis, 'fetch', async () => Response.json({ code: 'masking_failed' }, { status: 503 }));
  assert.equal((await callApi('POST', '/rename', { rename: true })).kind, 'rejected');
  assert.equal((await callApi('GET', '/themes')).kind, 'unreachable');
  t.mock.restoreAll();
  t.mock.method(globalThis, 'fetch', async () => Response.json({ code: 'busy' }, { status: 503 }));
  assert.equal((await callApi('POST', '/rename', { rename: true })).kind, 'unreachable');
});
