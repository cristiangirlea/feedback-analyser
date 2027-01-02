import assert from 'node:assert/strict';
import { test } from 'node:test';
import { ERASE_PROBLEMS, afterErase, eraseWorkspace } from './erase.ts';

test('erase sends only the exact confirmation in the body and refuses a stale workspace', async () => {
  const caller = { token: 'test', address: '192.0.2.1', workspaceId: 7 };
  const fields = { name: ' Example ', password: ' test ', workspace_id: '7', email: 'ignored' };
  const result = await eraseWorkspace(caller, fields, async (method, path, options) => {
    assert.equal(method, 'DELETE');
    assert.equal(path, '/workspaces/7');
    assert.deepEqual(options, { token: 'test', address: caller.address, json: { name: ' Example ', password: ' test ' } });
    return { kind: 'ok', status: 204, body: {} };
  });
  assert.deepEqual(afterErase(result), { location: '/login?notice=erased', clear: true });
  const stale = await eraseWorkspace(caller, { ...fields, workspace_id: '8' }, async () => assert.fail('sent'));
  assert.deepEqual(afterErase(stale), { location: '/workspaces/erase?error=changed', clear: false });
});

test('erase shows each refusal without copying any service text or password', () => {
  const rejected = (status: number, errors: unknown = {}) => afterErase({ kind: 'rejected', status, body: { message: 'private', errors } });
  for (const [status, code] of [[403, 'forbidden'], [404, 'missing'], [423, 'exporting'], [503, 'busy'], [400, 'unreachable']] as const) {
    assert.deepEqual(rejected(status), { location: '/workspaces/erase?error=' + code, clear: false });
    assert.ok(ERASE_PROBLEMS[code]);
  }
  for (const field of ['name', 'password']) {
    assert.deepEqual(rejected(422, { [field]: ['private'] }), { location: '/workspaces/erase?error=' + field, clear: false });
    assert.ok(ERASE_PROBLEMS[field]);
  }
  assert.equal(rejected(422, { name: [], password: [] }).location, '/workspaces/erase?error=both');
  assert.equal(afterErase({ kind: 'rate_limited', retryAfter: 3 }).location, '/workspaces/erase?error=rate&wait=3');
  assert.equal(afterErase({ kind: 'unreachable' }).location, '/workspaces/erase?error=unreachable');
  assert.deepEqual(afterErase({ kind: 'unauthorised' }), { location: '/login?expired=1', clear: true });
});
