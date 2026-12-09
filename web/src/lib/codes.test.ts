import assert from 'node:assert/strict';
import { test } from 'node:test';
import { withCode } from './codes.ts';

test('a code goes into the address, and a wait only when there is one', () => {
  assert.equal(withCode('/sources', 'rate', 17), '/sources?error=rate&wait=17');
  assert.equal(withCode('/sources', 'rate', null), '/sources?error=rate');
  assert.equal(withCode('/sources', 'unreachable'), '/sources?error=unreachable');
  assert.equal(withCode('/workspaces?to=4', 'rate', 9), '/workspaces?to=4&error=rate&wait=9');
  assert.equal(withCode('/workspaces?to=4', 'rate', null), '/workspaces?to=4&error=rate');
});
