import assert from 'node:assert/strict';
import { test } from 'node:test';
import { listOf, mappingFromForm, moment, placeOf, publicHeld, publicImport, publicPreview, publicRow, publicSource, sizeText, type Column } from './import-shapes.ts';

const COLUMNS: Column[] = [
  { name: 'ticket', personal: false, freeText: false },
  { name: 'comment', personal: false, freeText: true },
  { name: 'email', personal: true, freeText: false },
  { name: 'product', personal: false, freeText: false },
];

test('a source keeps id, name and its mapping, and nothing else', () => {
  const rebuilt = publicSource({
    id: 3,
    name: 'Survey',
    column_mapping: { text: 'comment', external_id: 'ticket', date: null, rating: '', labels: ['product', 7, ''], secret: 'x' },
    workspace_id: 9,
  });
  assert.deepEqual(rebuilt, {
    id: 3,
    name: 'Survey',
    mapping: { text: 'comment', externalId: 'ticket', date: null, rating: null, language: null, labels: ['product'] },
  });
  assert.deepEqual(publicSource({ id: 3, name: 'Survey', column_mapping: null }), { id: 3, name: 'Survey', mapping: null });
  assert.equal(publicSource({ id: 0, name: 'Survey' }), null);
  assert.equal(publicSource({ id: 3 }), null);
});

test('an import keeps its named fields; the name of the file, the fingerprint and the name on the disk are never shown', () => {
  const rebuilt = publicImport({
    id: 5,
    source_id: 3,
    file_name: 'march.csv',
    format: 'csv',
    size_bytes: 2048,
    created_at: '2026-12-07T11:29:27Z',
    status: 'parsed',
    failure: null,
    rows: { read: 4, new: 2, duplicate: 1, rejected: 1 },
    file_hash: 'abc',
    stored_name: 'def',
  });
  assert.deepEqual(rebuilt, {
    id: 5,
    sourceId: 3,
    uploadedAt: '2026-12-07 11:29 UTC',
    format: 'csv',
    sizeBytes: 2048,
    status: 'parsed',
    failure: null,
    held: null,
    rows: { read: 4, new: 2, duplicate: 1, rejected: 1 },
  });
});

test('a hold keeps its id, line, reason code and deadline, and nothing else of the row', () => {
  const good = { id: 5, source_id: 3, status: 'parsed', rows: { read: 2, new: 2, duplicate: 0, rejected: 0 } };
  const id = '0b0f6c1e-2a54-4c1d-9a4e-5d6f7a8b9c0d';
  assert.deepEqual(publicImport({ ...good, held: { id, line: 4, reason: 'mask_timed_out', since: '2026-12-07T11:29:27Z', until: '2026-12-07T13:29:27Z', text: 'x' } })?.held, {
    id,
    line: 4,
    reason: 'mask_timed_out',
    until: '2026-12-07 13:29:27 UTC',
  });
  // An id or a deadline that is not one is not kept; the hold of a failed import has neither id nor, from an older report, a deadline.
  assert.deepEqual(publicHeld({ id: 'line-4"><b>', line: 4, reason: 'mask_failed', until: 'tomorrow' }), { id: null, line: 4, reason: 'mask_failed', until: null });
  for (const held of [null, { line: 0, reason: 'mask_failed' }, { line: 4, reason: 'Masking <b>failed</b>' }, { line: '4', reason: 'mask_failed' }, 'line 4']) {
    assert.equal(publicImport({ ...good, held })?.held, null, JSON.stringify(held));
  }
  assert.deepEqual(publicHeld({ line: 2, reason: 'mask_failed' }), { id: null, line: 2, reason: 'mask_failed', until: null });
});

test('an import whose status or counts are not what they should be is dropped', () => {
  const good = { id: 5, source_id: 3, status: 'parsed', rows: { read: 1, new: 1, duplicate: 0, rejected: 0 } };
  assert.notEqual(publicImport(good), null);
  for (const change of [{ status: 'Parsed and <b>bold</b>' }, { status: 7 }, { rows: { read: -1, new: 1, duplicate: 0, rejected: 0 } }, { rows: { read: 1 } }, { source_id: 'x' }]) {
    assert.equal(publicImport({ ...good, ...change }), null, JSON.stringify(change));
  }
  // A failure, a format or a moment that is not what it should be is left out, not shown.
  const odd = publicImport({ ...good, failure: 'Something the API wrote', format: 'A file <i>format</i>', created_at: 'yesterday at noon', size_bytes: -4 });
  assert.deepEqual([odd?.failure, odd?.format, odd?.uploadedAt, odd?.sizeBytes], [null, null, null, null]);
});

test('a moment is shown as a date and a time in UTC, and a size in the unit that reads best', () => {
  assert.equal(moment('2026-12-07T11:29:27.000000Z'), '2026-12-07 11:29 UTC');
  // A deadline keeps its seconds, so it never reads earlier than the API's.
  assert.equal(moment('2026-12-07T13:29:59Z', true), '2026-12-07 13:29:59 UTC');
  for (const value of ['2026-12-07', '2026-12-07T11:29:27+02:00', '<b>2026-12-07T11:29:27Z</b>', 7, null]) {
    assert.equal(moment(value), null, String(value));
  }
  assert.deepEqual([sizeText(512), sizeText(2048), sizeText(1572864), sizeText(null)], ['512 bytes', '2 KB', '1.5 MB', null]);
});

test('a preview keeps the columns only', () => {
  const rebuilt = publicPreview({ format: 'csv', columns: [{ name: 'comment', personal: false, free_text: true, sample: 'x' }], rows: [{ line: 2, cells: [] }] });
  assert.deepEqual(rebuilt, { columns: [{ name: 'comment', personal: false, freeText: true }], hasHeader: true, recordsRead: 0 });
  assert.equal(publicPreview({ records_read: 3, columns: [] })?.recordsRead, 3);
  assert.equal(publicPreview({ has_header: false, columns: [] })?.hasHeader, false);
  assert.equal(publicPreview({ columns: [{ name: '' }] }), null);
  assert.equal(publicPreview({ columns: 'comment' }), null);
});

test('a row is a line, a status code and a reason code', () => {
  assert.deepEqual(publicRow({ file_name: 'a.csv', line: 4, status: 'quarantined', reason: 'missing_text', text: 'x' }), { line: 4, status: 'quarantined', reason: 'missing_text', skipped: false });
  assert.deepEqual(publicRow({ line: 4, status: 'quarantined', reason: 'mask_timed_out', skipped: true }), { line: 4, status: 'quarantined', reason: 'mask_timed_out', skipped: true });
  assert.equal(publicRow({ line: 4, status: 'quarantined', reason: 'mask_failed', skipped: 'yes' })?.skipped, false);
  assert.deepEqual(publicRow({ line: 4, status: 'pending', reason: null }), { line: 4, status: 'pending', reason: null, skipped: false });
  assert.equal(publicRow({ line: 0, status: 'pending' }), null);
  assert.equal(listOf([{ line: 1, status: 'pending' }, { line: 'two' }], publicRow), null);
  assert.deepEqual(listOf([], publicRow), []);
});

test('a form chooses columns by their place, and gets back the names the preview listed', () => {
  const choice = mappingFromForm({ text: '1', external_id: '0', date: '', label_1: '3', label_4: '' }, COLUMNS);
  assert.deepEqual(choice, {
    ok: true,
    mapping: { text: 'comment', external_id: 'ticket', date: null, rating: null, language: null, labels: ['product'] },
  });
});

test('a form that names no text column, a column twice, or anything but a place in the list is refused', () => {
  assert.deepEqual(mappingFromForm({}, COLUMNS), { ok: false, problem: 'text' });
  assert.deepEqual(mappingFromForm({ text: '' }, COLUMNS), { ok: false, problem: 'text' });
  assert.deepEqual(mappingFromForm({ text: '1', rating: '1' }, COLUMNS), { ok: false, problem: 'twice' });
  assert.deepEqual(mappingFromForm({ text: '1', label_1: '3', label_2: '3' }, COLUMNS), { ok: false, problem: 'twice' });
  for (const value of ['comment', '9', '-1', '1.0', '01', ' 1', '__proto__', 'constructor', ['1']]) {
    assert.deepEqual(mappingFromForm({ text: value }, COLUMNS), { ok: false, problem: 'column' }, String(value));
  }
});

test('a saved column is shown as chosen only when the file has it', () => {
  assert.equal(placeOf(COLUMNS, 'product'), '3');
  assert.equal(placeOf(COLUMNS, 'gone'), '');
  assert.equal(placeOf(COLUMNS, null), '');
  assert.equal(placeOf(COLUMNS, undefined), '');
});
