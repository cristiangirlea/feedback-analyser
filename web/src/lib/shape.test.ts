import assert from 'node:assert/strict';
import { test } from 'node:test';
import { publicUser, publicWorkspace, publicWorkspaces } from './shape.ts';

test('a workspace keeps id, name and role and nothing else', () => {
  const rebuilt = publicWorkspace({ id: 7, name: 'Support', role: 'editor', plan: 'internal', owner_email: 'someone@example.test' });
  assert.deepEqual(rebuilt, { id: 7, name: 'Support', role: 'editor' });
});

test('a workspace that is not one is dropped', () => {
  for (const value of [
    null,
    'x',
    [],
    { id: '7', name: 'A', role: 'owner' },
    { id: 0, name: 'A', role: 'owner' },
    { id: 7, name: 3, role: 'owner' },
    { id: 7, name: 'A', role: 'admin' },
  ]) {
    assert.equal(publicWorkspace(value), null, JSON.stringify(value));
  }
});

test('a list is rebuilt entry by entry, or refused whole', () => {
  assert.deepEqual(publicWorkspaces([{ id: 1, name: 'A', role: 'owner', secret: 'x' }]), [{ id: 1, name: 'A', role: 'owner' }]);
  assert.equal(publicWorkspaces([{ id: 1, name: 'A', role: 'owner' }, { id: 2 }]), null);
  assert.equal(publicWorkspaces({ data: [] }), null);
});

test('a person keeps id, name and email and nothing else', () => {
  assert.deepEqual(publicUser({ id: 3, name: 'Ada', email: 'ada@example.test', password: 'x' }), { id: 3, name: 'Ada', email: 'ada@example.test' });
  assert.equal(publicUser({ id: 3, name: 'Ada' }), null);
});
