import assert from 'node:assert/strict';
import { test } from 'node:test';
import { failureText } from './failure.ts';

test('a refused token is never shown as a failure of the service', () => {
  assert.equal(failureText({ kind: 'expired' }), null);
});

test('a limit and an unreachable service have their own words', () => {
  assert.equal(failureText({ kind: 'rate_limited', retryAfter: 17 }), 'Too many attempts. Wait 17 seconds and try again.');
  assert.equal(failureText({ kind: 'rate_limited', retryAfter: null }), 'Too many attempts. Try again later.');
  assert.equal(failureText({ kind: 'unreachable' }), 'The service cannot be reached just now. Try again in a moment.');
});
