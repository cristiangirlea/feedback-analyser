import assert from 'node:assert/strict';
import { test } from 'node:test';
import { clientAddress, readHops } from './address.mjs';

test('with no proxy the connection is the address, whatever the client wrote', () => {
  assert.equal(clientAddress('198.51.100.7', undefined, 0), '198.51.100.7');
  assert.equal(clientAddress('198.51.100.7', '203.0.113.9', 0), '198.51.100.7');
  assert.equal(clientAddress('::ffff:198.51.100.7', '203.0.113.9', 0), '198.51.100.7');
  assert.equal(clientAddress('2001:db8::1', '', 0), '2001:db8::1');
});

test('with one proxy the address is the one that proxy appended', () => {
  assert.equal(clientAddress('192.0.2.1', '198.51.100.7', 1), '198.51.100.7');
  assert.equal(clientAddress('192.0.2.1', '203.0.113.9, 198.51.100.7', 1), '198.51.100.7');
});

test('with two proxies a client-written entry further left is still ignored', () => {
  assert.equal(clientAddress('192.0.2.2', '203.0.113.9, 198.51.100.7, 192.0.2.1', 2), '198.51.100.7');
});

test('a chain shorter than the proxies named, or an entry that is no address, falls back to the connection', () => {
  assert.equal(clientAddress('192.0.2.1', undefined, 1), '192.0.2.1');
  assert.equal(clientAddress('192.0.2.1', '198.51.100.7', 3), '192.0.2.1');
  assert.equal(clientAddress('192.0.2.1', 'unknown', 1), '192.0.2.1');
  assert.equal(clientAddress('192.0.2.1', '198.51.100.7\r\nX-Other: 1', 1), '192.0.2.1');
  assert.equal(clientAddress(undefined, undefined, 0), '');
});

test('the number of proxies is a small whole number or the start fails', () => {
  assert.equal(readHops(undefined), 0);
  assert.equal(readHops(''), 0);
  assert.equal(readHops('0'), 0);
  assert.equal(readHops('2'), 2);
  for (const value of ['-1', '1.5', 'one', '01', '100', ' 1', '1 ']) {
    assert.throws(() => readHops(value), /TRUSTED_PROXY_HOPS/, value);
  }
});
