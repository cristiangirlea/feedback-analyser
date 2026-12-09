import assert from 'node:assert/strict';
import { test } from 'node:test';
import { REQUEST_QUERY_HEADER, entryQuery, forCurrentWorkspace, withoutWorkspace, workspaceOf } from './request-query.ts';

test('the query is taken from the entry only when it carries the entry key', () => {
  const before = process.env.CLIENT_ADDRESS_KEY;
  try {
    process.env.CLIENT_ADDRESS_KEY = 'k1';
    assert.equal(entryQuery(new Headers({ [REQUEST_QUERY_HEADER]: 'k1 q=late%FF' })), 'q=late%FF');
    assert.equal(entryQuery(new Headers({ [REQUEST_QUERY_HEADER]: 'k1 ' })), '');
    // Written by a client: no key, or another one.
    assert.equal(entryQuery(new Headers({ [REQUEST_QUERY_HEADER]: 'q=late' })), null);
    assert.equal(entryQuery(new Headers({ [REQUEST_QUERY_HEADER]: 'k2 q=late' })), null);
    assert.equal(entryQuery(new Headers()), null);
    delete process.env.CLIENT_ADDRESS_KEY;
    assert.equal(entryQuery(new Headers({ [REQUEST_QUERY_HEADER]: ' q=late' })), null);
  } finally {
    if (before === undefined) delete process.env.CLIENT_ADDRESS_KEY;
    else process.env.CLIENT_ADDRESS_KEY = before;
  }
});

test('the workspace is the one part of the address the site reads', () => {
  assert.deepEqual(workspaceOf(''), { kind: 'absent' });
  assert.deepEqual(workspaceOf('q=late&workspaces=2'), { kind: 'absent' });
  assert.deepEqual(workspaceOf('workspace=12&q=late%FF'), { kind: 'id', id: 12 });
  assert.deepEqual(workspaceOf('q=x&%77orkspace=3'), { kind: 'id', id: 3 });
  for (const query of ['workspace=mine', 'workspace=', 'workspace', 'workspace=1&workspace=1', 'workspace=01', 'workspace=%FF']) {
    assert.deepEqual(workspaceOf(query), { kind: 'unreadable' }, query);
  }
});

test('without its workspace the rest of the address is kept byte for byte', () => {
  assert.equal(withoutWorkspace('workspace=3&q=late%FF&q=parcel&label[][name]=a'), 'q=late%FF&q=parcel&label[][name]=a');
  assert.equal(withoutWorkspace('q=%20%20%20&_rsc=x1&workspace=x'), 'q=%20%20%20');
  assert.equal(withoutWorkspace(''), '');
});

test('the filter for the current workspace starts at its first page', () => {
  assert.equal(forCurrentWorkspace('workspace=3&q=late%FF&cursor=abc&%63ursor=def&rating=2'), 'q=late%FF&rating=2');
  assert.equal(forCurrentWorkspace('workspace=3&cursors=x&_rsc=1'), 'cursors=x');
});
