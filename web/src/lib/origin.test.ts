import assert from 'node:assert/strict';
import { test } from 'node:test';
import { originAllowed, parseSiteOrigin } from './origin.ts';

test('a well-formed origin is taken as written', () => {
  assert.equal(parseSiteOrigin('https://feedback.example.invalid'), 'https://feedback.example.invalid');
  assert.equal(parseSiteOrigin('http://localhost:3000'), 'http://localhost:3000');
});

test('a missing or malformed origin stops the start', () => {
  for (const value of [
    undefined,
    '',
    'feedback.example.invalid',
    'https://feedback.example.invalid/',
    'https://feedback.example.invalid/path',
    'https://feedback.example.invalid:443',
    'https://Feedback.example.invalid',
    'https://user@feedback.example.invalid',
    'ftp://feedback.example.invalid',
    'null',
    ' https://feedback.example.invalid',
  ]) {
    assert.throws(() => parseSiteOrigin(value), /SITE_ORIGIN/, String(value));
  }
});

test('only the exact origin is this site', () => {
  const site = 'https://feedback.example.invalid';
  assert.equal(originAllowed(site, site), true);
  for (const origin of [
    null,
    '',
    'null',
    'http://feedback.example.invalid',
    'https://feedback.example.invalid:8443',
    'https://feedback.example.invalid.other.example.invalid',
    'https://other.example.invalid',
    'https://feedback.example.invalid/',
    'HTTPS://FEEDBACK.EXAMPLE.INVALID',
  ]) {
    assert.equal(originAllowed(origin, site), false, String(origin));
  }
});
