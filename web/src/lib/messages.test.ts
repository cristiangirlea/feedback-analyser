import assert from 'node:assert/strict';
import { test } from 'node:test';
import { MAPPING_PROBLEMS, formProblem, rateLimitText, signInProblem, waitFrom } from './messages.ts';

test('a limit names the time only when there is one', () => {
  assert.equal(rateLimitText(17), 'Too many attempts. Wait 17 seconds and try again.');
  assert.equal(rateLimitText(1), 'Too many attempts. Wait 1 second and try again.');
  assert.equal(rateLimitText(null), 'Too many attempts. Try again later.');
});

test('a wait from a page address is a positive whole number of at most four digits, or none', () => {
  assert.equal(waitFrom('17'), 17);
  assert.equal(waitFrom('3600'), 3600);
  for (const value of [undefined, '', '0', '-5', '2.5', 'soon', '12345', ['17']]) assert.equal(waitFrom(value), null, String(value));
});

test('the sign-in page and the forms make up no time when the address carries none', () => {
  assert.deepEqual(signInProblem('rate', '17'), { text: 'Too many attempts. Wait 17 seconds and try again.' });
  assert.deepEqual(signInProblem('rate', undefined), { text: 'Too many attempts. Try again later.' });
  assert.equal(formProblem(MAPPING_PROBLEMS, 'rate', '9'), 'Too many attempts. Wait 9 seconds and try again.');
  assert.equal(formProblem(MAPPING_PROBLEMS, 'rate', 'x'), 'Too many attempts. Try again later.');
});
