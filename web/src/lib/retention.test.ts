import assert from 'node:assert/strict';
import { test } from 'node:test';
import { confirmation, confirmed, months, preview, setting } from './retention.ts';

test('retention accepts only whole months and a matching dated preview', () => {
  for (const bad of ['0', '121', '-2', '1.0', '1e1', 'true', ' 3', ['1'], null]) assert.equal(months(bad), null);
  assert.equal(months('1'), 1);
  assert.equal(months('120'), 120);
  assert.deepEqual(setting({ retention_months: null }), { months: null });
  assert.equal(setting({ retention_months: '3' }), null);
  const data = { months: 2, count: 0, before: '2028-02-29' };
  assert.deepEqual(preview(data, 2), data);
  for (const change of [{ count: -1 }, { count: '3' }, { months: 1 }, { before: '2027-02-29' }]) {
    assert.equal(preview({ ...data, ...change }, 2), null);
  }
});

test('confirmation binds the session, workspace and every figure shown', () => {
  const caller = { token: 'test session', workspaceId: 7, address: undefined };
  const shown = { months: 12, before: '2027-01-02', count: 8 };
  const proof = confirmation(caller, shown);
  assert.ok(confirmed(caller, shown, proof));
  for (const change of [{ months: 1 }, { count: 9 }, { before: '2027-01-03' }]) {
    assert.ok(!confirmed(caller, { ...shown, ...change }, proof));
  }
  assert.ok(!confirmed({ ...caller, workspaceId: 8 }, shown, proof));
  assert.ok(!confirmed({ ...caller, token: 'another session' }, shown, proof));
  for (const forged of ['', 'a'.repeat(64), null]) assert.ok(!confirmed(caller, shown, forged));
});
