import assert from 'node:assert/strict';
import { test } from 'node:test';
import nextConfig from '../../next.config.ts';

test('the server, also in development, logs no request or fetch address, which can carry search words', () => {
  assert.equal(nextConfig.logging, false);
});
