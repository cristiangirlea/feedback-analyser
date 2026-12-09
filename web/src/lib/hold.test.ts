import assert from 'node:assert/strict';
import { test } from 'node:test';
import { HOLD_ACTIONS, HOLD_NOTICES, afterHold, holdView } from './hold.ts';
import { HELD_REASONS, HOLD_PROBLEMS, heldReasonText } from './messages.ts';

test('a skip or a resume the API did goes back to the import with its notice', () => {
  for (const action of HOLD_ACTIONS) {
    assert.equal(afterHold({ kind: 'ok', status: 200, body: {} }, 7, action), `/imports/7?notice=${action}`);
    assert.ok(HOLD_NOTICES[action].length > 0);
  }
});

test('a refusal goes back to the import with a code the page knows, and a missing import to the sources', () => {
  const rejected = (status: number) => ({ kind: 'rejected' as const, status, body: { message: 'words of the API', reason: 'import_not_held' } });
  assert.equal(afterHold(rejected(409), 7, 'skip'), '/imports/7?error=not-held');
  // A hold that changed since the page was loaded, or ran out, is told apart; any other code is not-held.
  const conflict = (reason: string) => ({ kind: 'rejected' as const, status: 409, body: { message: 'words of the API', reason } });
  assert.equal(afterHold(conflict('hold_changed'), 7, 'skip'), '/imports/7?error=changed');
  assert.equal(afterHold(conflict('held_unresolved'), 7, 'resume'), '/imports/7?error=expired');
  assert.equal(afterHold(conflict('toString'), 7, 'resume'), '/imports/7?error=not-held');
  assert.equal(afterHold(rejected(403), 7, 'resume'), '/imports/7?error=forbidden');
  assert.equal(afterHold(rejected(404), 7, 'skip'), '/sources?error=missing');
  assert.equal(afterHold(rejected(422), 7, 'skip'), '/imports/7?error=unreachable');
  assert.equal(afterHold({ kind: 'unreachable' }, 7, 'resume'), '/imports/7?error=unreachable');
  for (const code of ['not-held', 'changed', 'expired', 'forbidden', 'unreachable']) {
    assert.ok(Object.hasOwn(HOLD_PROBLEMS, code), code);
  }
});

test('the reason of a hold is told in words for both codes, and in general words for any other', () => {
  assert.deepEqual(Object.keys(HELD_REASONS).sort(), ['mask_failed', 'mask_timed_out']);
  assert.equal(heldReasonText('mask_timed_out'), 'masking it kept running out of time');
  assert.equal(heldReasonText('toString'), 'masking it kept ending without an answer');
});

test('the hold is shown only for a held import that is still being masked, and its buttons only to someone who may manage sources', () => {
  const held = { id: '0b0f6c1e-2a54-4c1d-9a4e-5d6f7a8b9c0d', line: 2, reason: 'mask_timed_out', until: '2026-12-09 11:29:59 UTC' };
  assert.equal(holdView('parsed', held, true), 'hold-and-actions');
  assert.equal(holdView('parsed', held, false), 'hold');
  assert.equal(holdView('parsed', null, true), 'none');
  // A failed import keeps the held row in its report, which the failure notice tells; nothing is left to skip.
  for (const status of ['failed', 'finished', 'queued']) {
    assert.equal(holdView(status, held, true), 'none', status);
  }
});
