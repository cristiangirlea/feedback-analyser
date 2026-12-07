import assert from 'node:assert/strict';
import { test } from 'node:test';
import { parseForm } from './form.ts';

test('a form body is read as a browser writes it', () => {
  assert.deepEqual(parseForm(''), {});
  assert.deepEqual(parseForm('workspace_id=7&password=a+b%26c%3D%C3%A9'), { workspace_id: '7', password: 'a b&c=é' });
  assert.deepEqual(parseForm('flag&empty=&&x=1'), { flag: '', empty: '', x: '1' });
  assert.deepEqual(parseForm('a=1&a=2'), { a: '1' });
});

test('percent-encoding that does not decode makes the body unreadable', () => {
  for (const text of ['bad=%FF', 'bad=%C3', '%FF=1', 'password=%', 'password=%zz', 'ok=1&bad=%E0%80']) {
    assert.equal(parseForm(text), null, text);
  }
});
