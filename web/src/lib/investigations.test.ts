import assert from 'node:assert/strict';
import { test } from 'node:test';
import { draftProblem, exactQuote, readDecision, readEdit } from './draft.ts';
import { publicInvestigation, publicQueue, themeAlerts } from './investigation-shapes.ts';
import { canDownload, evidenceText, queueQuery, stateText } from './investigations.ts';
import { UNREACHABLE_TEXT } from './messages.ts';

const starter = { id: 2, name: 'Jo' };
const row = {
  id: 8, status: 'awaiting_approval', reason: null, theme: { id: 3, name: 'Parcels', status: 'proposed' },
  alert_id: 7, alert_week: '2026-03-16', started_by: starter, started_at: '2026-03-24T11:00:00Z', decision: null, decided_by: null,
};
const counts = { mentions: 2, negative: 1, mixed: 1 };
const first = { ...counts, comments: 4, share: 0.5, from: '2026-03-09', to: '2026-03-15' };
const second = { ...first, from: '2026-03-16', to: '2026-03-22' };
const citation = { comment_id: 9, quote: 'late', date: null, rating: 0, deleted: false };
const draft = {
  revision: 1, status: 'pending', type: 'internal_ticket', text: 'Ask the depot.', changed: 'More delays.', cause_guess: 'Snow.',
  doubt: true, figures: { ...counts, first, second }, evidence: [citation, { ...citation, comment_id: 10 }],
  lost_evidence: false, reviewer: null, reviewed_at: null,
};

test('queue checks every row, order, filter and workspace count', () => {
  const meta = { total: 3, awaiting_approval: 2, per_page: 2, next_cursor: 'abc' };
  const failed = { ...row, id: 7, status: 'failed', reason: 'age_limit' };
  const value = { data: [{ ...row, internal: true }, failed], meta };
  const page = publicQueue(value);
  assert.deepEqual(page, { rows: [row, failed], waiting: 2, total: 3, next: 'abc' });
  assert.match(stateText(page!.rows[1]), /ran out of time/);
  assert.equal(publicQueue(value, 'approved'), null);
  assert.equal(publicQueue({ ...value, data: [failed, row] }), null);
  assert.equal(publicQueue({ ...value, meta: { ...meta, awaiting_approval: -1 } }), null);
  for (const change of [{ status: 'unknown' }, { theme: {} }, { started_by: null }, { alert_week: '2026-02-31' }, { reason: 'bad' }]) {
    assert.equal(publicQueue({ ...value, data: [row, { ...row, id: 6, ...change }] }), null);
  }
  assert.equal(queueQuery(7, 'failed', 'a+&'), 'workspace=7&status=failed&cursor=a%2B%26');
});

test('the evidence describes agreement between comments', () => {
  assert.equal(evidenceText(true), 'The comments disagree: some are negative and some are not.');
  assert.equal(evidenceText(false), 'The figures show no clear disagreement.');
});

test('detail checks periods, evidence and the requested investigation', () => {
  const detail = { ...row, draft };
  assert.deepEqual(publicInvestigation({ ...detail, draft: { ...draft, internal: true } }, 8), detail);
  assert.equal(publicInvestigation(detail, 9), null);
  assert.equal(publicInvestigation({ ...row, draft: null }), null);
  for (const change of [{ revision: 0 }, { doubt: 1 }, { type: 'other' }, { status: 'approved' }, { lost_evidence: true },
    { evidence: [citation, citation] }, { evidence: [citation, { ...citation, comment_id: 10, deleted: true }] },
    { figures: { ...draft.figures, first: { ...first, share: 0.8 } } }, { figures: { ...draft.figures, second: first } }]) {
    assert.equal(publicInvestigation({ ...row, draft: { ...draft, ...change } }), null);
  }
});

test('a decided draft survives cancellation and the loss of all its sources', () => {
  const evidence = draft.evidence.map((item) => ({ ...item, quote: null, deleted: true, rating: null }));
  const reviewed = { ...draft, status: 'approved', evidence, lost_evidence: true, reviewer: starter, reviewed_at: row.started_at };
  const run = { ...row, status: 'cancelled', decision: 'approved', decided_by: starter, draft: reviewed };
  assert.deepEqual(publicInvestigation(run), run);
  assert.equal(publicInvestigation({ ...run, decided_by: { ...starter, id: 4 } }), null);
  assert.equal(publicInvestigation({ ...run, status: 'rejected' }), null);
});

test('every state the app can send is shown', () => {
  const reviewed = { status: 'approved', reviewer: starter, reviewed_at: row.started_at };
  const lost = { ...citation, comment_id: 11, quote: null, deleted: true, rating: null };
  const empty = { ...first, mentions: 0, negative: 0, mixed: 0, comments: 0, share: null };
  for (const [run, change] of [
    [{ status: 'cancelled' }, { status: 'cancelled' }],
    [{ status: 'running', decision: 'approved', decided_by: starter }, reviewed],
    [{}, { evidence: [citation, lost] }],
    [{}, { evidence: [citation, { ...citation, quote: 'late\r\nagain' }, { ...citation, comment_id: 10 }] }],
    [{}, { figures: { ...counts, first: empty, second } }],
  ]) {
    const detail = { ...row, ...run, draft: { ...draft, ...change } };
    assert.deepEqual(publicInvestigation(detail), detail);
  }
});

test('an approval stands when the run fails after it, and a rejection offers nothing', () => {
  const failed = { ...row, status: 'failed', reason: 'analyst_failed', decision: 'approved', decided_by: starter };
  const run = publicInvestigation({ ...failed, draft: { ...draft, status: 'approved', reviewer: starter, reviewed_at: row.started_at } })!;
  assert.ok(canDownload(run));
  assert.match(stateText(run), /approved, but .* failed afterwards .* still be downloaded/);
  for (const change of [{ status: 'running' }, { status: 'cancelled' }, { decision: 'rejected' }, { decision: null }] as const) {
    assert.ok(!canDownload({ ...run, ...change }));
  }
  assert.doesNotMatch(stateText({ ...run, decision: 'rejected' }), /downloaded/);
});

test('a dated alert must come from the requested theme', () => {
  const trend = { theme: row.theme, alerts: [{ id: 7, week_start: row.alert_week }] };
  assert.deepEqual(themeAlerts(trend, 3), [{ id: 7, week: row.alert_week }]);
  assert.equal(themeAlerts(trend, 4), null);
  assert.equal(themeAlerts({ ...trend, alerts: [{ id: 0, week_start: 'invalid' }] }, 3), null);
});

test('an edit keeps exact Unicode quotes and only the editable fields', () => {
  const evidence = [{ comment_id: '8', quote: '  late ' }, { comment_id: '2', quote: '😀'.repeat(200) }];
  const { type, text, changed, cause_guess, revision } = draft;
  const input = { ...draft, evidence };
  assert.deepEqual(readEdit(input), { edit: { type, text, changed, cause_guess, revision,
    evidence: evidence.map((item) => ({ ...item, comment_id: Number(item.comment_id) })) } });
  for (const change of [{ revision: 0 }, { type: 'constructor' }, { text: [] }, { evidence: [] }, { evidence: [evidence[0], evidence[0]] }]) {
    assert.ok('problem' in readEdit({ ...input, ...change }));
  }
  for (const change of [{ comment_id: '2x' }, { quote: ' ' }, { quote: '😀'.repeat(201) }]) {
    const bad = readEdit({ ...input, evidence: [evidence[0], { ...evidence[1], ...change }] });
    assert.ok('problem' in bad && bad.problem.index === 1);
  }
});

test('an edited quote gets its line ends back and an untouched one is left alone', () => {
  assert.equal(exactQuote('a\nb', 'a\r\nb\r\nc'), 'a\r\nb');
  assert.equal(exactQuote('a\nb\r\nc', 'a\nb\r\nc'), 'a\nb\r\nc');
  assert.equal(exactQuote('a\nb', 'a\nb\nc'), 'a\nb');
  assert.equal(exactQuote('a\nb'), 'a\nb');
});

test('a decision needs one confirmation and can send only the revision', () => {
  const decision = { revision: 2, confirm: 'yes' };
  assert.deepEqual(readDecision(decision), { revision: 2 });
  for (const change of [{ confirm: 'no' }, { revision: -1 }, { text: 'unsaved' }]) {
    assert.equal(readDecision({ ...decision, ...change }), null);
  }
});

test('refusals name only checked fields and rows and keep the service wait', () => {
  const refusal = (body: Record<string, unknown>, status = 422) => draftProblem({ kind: 'rejected', status, body });
  assert.equal(refusal({ code: 'invalid_brief', field: 'text' }).field, 'text');
  assert.equal(refusal({ code: 'invalid_quote', index: 0 }).index, 0);
  assert.match(refusal({ code: 'invalid_brief', field: 'changed' }).message, /on one line .* 360 characters/);
  assert.match(refusal({}, 404).message, /workspace you are signed in to now/);
  assert.equal(refusal({ code: 'stale_revision', revision: 3 }, 409).current, true);
  assert.match(refusal({ code: 'masking_failed' }, 503).message, /mask/);
  assert.match(draftProblem({ kind: 'rate_limited', retryAfter: 7 }).message, /7 seconds/);
  assert.ok(draftProblem({ kind: 'unauthorised' }).expired);
  for (const body of [{ code: 'invalid_quote', index: 6 }, { code: 'invalid_brief', field: 'toString' }, { code: 'unknown', message: 'raw' }]) {
    assert.deepEqual(refusal(body), { message: UNREACHABLE_TEXT });
  }
});

test('a deleted comment keeps a true note in a draft', () => {
  const lost = { ...citation, quote: null, deleted: true, rating: null, note: 'comment deleted' };
  const result = publicInvestigation({ ...row, status: 'cancelled', draft: {
    ...draft, status: 'cancelled', evidence: [lost, draft.evidence[1]],
  } });
  assert.equal(result?.draft?.evidence[0].note, 'comment deleted');
});
