import assert from 'node:assert/strict';
import { test } from 'node:test';
import { rawQuery } from './query.mjs';

test('the query string is kept as it arrived, repeated keys and odd spellings included', () => {
  assert.equal(rawQuery('/comments'), '');
  assert.equal(rawQuery('/comments?'), '');
  assert.equal(rawQuery('/comments?q=late&q=parcel'), 'q=late&q=parcel');
  assert.equal(rawQuery('/comments?q=late%FF&label[][name]=a&label[0][value]=b'), 'q=late%FF&label[][name]=a&label[0][value]=b');
  assert.equal(rawQuery('/comments?q=%EF%BF%BD+x&a=%2'), 'q=%EF%BF%BD+x&a=%2');
});

test('a byte a fetch would encode itself is encoded here, to the same byte', () => {
  // Latin-1 characters stand for the bytes of the request line.
  assert.equal(rawQuery('/comments?q=cafÃ©ÿ'), 'q=caf%C3%A9%FF');
  assert.equal(rawQuery('/comments?q="a"<b>\'c\'#d'), 'q=%22a%22%3Cb%3E%27c%27%23d');
  assert.equal(rawQuery('/comments?q=a\u0000\u007f b'), 'q=a%00%7F%20b');
});
