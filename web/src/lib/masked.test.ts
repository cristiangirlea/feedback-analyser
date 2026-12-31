import assert from 'node:assert/strict';
import { test } from 'node:test';
import { labelText, maskedText, passageBounds, pieces } from './masked.ts';

// What a person would read: text as it is, and each masked part as its label in brackets.
function shown(text: string, spans: { start: number; end: number; label: string }[]): string {
  return pieces(text, spans)
    .map((piece) => (piece.kind === 'text' ? piece.text : maskedText(piece.labels)))
    .join('');
}

test('a masked part is shown as its label, and the masked characters are not shown', () => {
  assert.equal(shown('Call Ada Lovelace today', [{ start: 5, end: 17, label: 'PERSON' }]), 'Call [PERSON] today');
  assert.deepEqual(pieces('Mail x@example.test', [{ start: 5, end: 19, label: 'EMAIL' }]), [
    { kind: 'text', text: 'Mail ' },
    { kind: 'masked', labels: ['EMAIL'] },
  ]);
});

test('the label comes from the span, never from the text', () => {
  // The text holds a placeholder that says something else; the span decides.
  assert.equal(shown('Sent by [EMAIL] yesterday', [{ start: 8, end: 15, label: 'PERSON' }]), 'Sent by [PERSON] yesterday');
  // A bracketed word with no span is text like any other.
  assert.equal(shown('Sent by [EMAIL] yesterday', []), 'Sent by [EMAIL] yesterday');
});

test('offsets count code points, so an emoji or a letter outside the basic plane counts once', () => {
  const text = '😞😞 ask [PERSON] now';
  assert.equal(shown(text, [{ start: 7, end: 15, label: 'PERSON' }]), '😞😞 ask [PERSON] now');
  // A skin tone is a code point of its own.
  assert.equal(shown('👍🏽 Bob!', [{ start: 3, end: 6, label: 'PERSON' }]), '👍🏽 [PERSON]!');
  assert.equal(shown('𝒜𝒷 Zoë', [{ start: 3, end: 6, label: 'PERSON' }]), '𝒜𝒷 [PERSON]');
});

test('a combining mark is a code point of its own, as the API counts it', () => {
  // "Zoe" with a combining diaeresis: five code points before the span.
  const text = 'Zoë, [PERSON]';
  assert.equal(shown(text, [{ start: 6, end: 14, label: 'PERSON' }]), 'Zoë, [PERSON]');
  // A span that ends between a letter and its mark leaves the mark as text.
  assert.equal(shown('Zoë hi', [{ start: 0, end: 3, label: 'PERSON' }]), '[PERSON]̈ hi');
});

test('overlapping spans are one masked part with both labels; adjacent spans stay two', () => {
  const text = 'ada@example.test';
  assert.equal(
    shown(text, [
      { start: 0, end: 16, label: 'EMAIL' },
      { start: 0, end: 3, label: 'PERSON' },
    ]),
    // Labels in the order of their places: by start, then by end.
    '[PERSON/EMAIL]',
  );
  assert.equal(
    shown('AdaLovelace', [
      { start: 0, end: 3, label: 'PERSON' },
      { start: 3, end: 11, label: 'PERSON' },
    ]),
    '[PERSON][PERSON]',
  );
  // The same label twice over one place is said once.
  assert.equal(
    shown('Ada x', [
      { start: 0, end: 3, label: 'PERSON' },
      { start: 1, end: 2, label: 'PERSON' },
    ]),
    '[PERSON] x',
  );
});

test('spans in any order, out of range or empty are handled without showing masked text', () => {
  assert.equal(
    shown('a b c', [
      { start: 4, end: 5, label: 'C' },
      { start: 0, end: 1, label: 'A' },
    ]),
    '[A] b [C]',
  );
  // Beyond the end is cut at the end, before the start at the start; an empty or reversed span is dropped.
  assert.equal(shown('abc', [{ start: 1, end: 99, label: 'X' }]), 'a[X]');
  assert.equal(shown('abc', [{ start: -4, end: 1, label: 'X' }]), '[X]bc');
  assert.equal(shown('abc', [{ start: 2, end: 2, label: 'X' }, { start: 2, end: 1, label: 'Y' }]), 'abc');
});

test('a label that is not a plain code is shown as a generic mark', () => {
  assert.equal(labelText('PERSON'), 'PERSON');
  assert.equal(labelText('<script>'), 'MASKED');
  assert.equal(labelText('Ada Lovelace'), 'MASKED');
  assert.equal(shown('Ada', [{ start: 0, end: 3, label: 'Ada' }]), '[MASKED]');
});

test('a passage crossing a mask marks the whole label and preserves its edges', () => {
  assert.deepEqual(pieces('😀abc####xyz', [{ start: 4, end: 8, label: 'PERSON' }], [{ start: 2, end: 6 }, { start: 7, end: 9 }]), [
    { kind: 'text', text: '😀a' },
    { kind: 'text', text: 'bc', marked: true },
    { kind: 'masked', labels: ['PERSON'], marked: true },
    { kind: 'text', text: 'x', marked: true },
    { kind: 'text', text: 'yz' },
  ]);
});

test('a passage across a mask has one beginning and one end', () => {
  const spans = [{ start: 4, end: 8, label: 'PERSON' }];
  for (const ranges of [
    [{ start: 2, end: 9 }],
    [{ start: 2, end: 6 }, { start: 7, end: 9 }],
    [{ start: 2, end: 4 }, { start: 4, end: 6 }, { start: 5, end: 9 }],
  ]) {
    const parts = pieces('😀abc####xyz', spans, ranges);
    assert.deepEqual(parts.flatMap((part, index) => part.marked ? [passageBounds(parts, index)] : []), [
      { begins: true, ends: false },
      { begins: false, ends: false },
      { begins: false, ends: true },
    ]);
  }
});
