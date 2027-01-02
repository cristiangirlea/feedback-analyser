import assert from 'node:assert/strict';
import { test } from 'node:test';
import { completeZip } from './zip.ts';

// One file, and a directory of ten bytes that starts after the first thirty.
const end = [0x50, 0x4b, 5, 6, 0, 0, 0, 0, 1, 0, 1, 0, 10, 0, 0, 0, 30, 0, 0, 0, 0, 0];
const whole = [...Array(40).keys(), ...end];
const bodyOf = (...chunks: number[][]) => new ReadableStream<Uint8Array>({
  start(controller) {
    for (const chunk of chunks) controller.enqueue(new Uint8Array(chunk));
    controller.close();
  },
});
const read = async (...chunks: number[][]) => [...new Uint8Array(await new Response(completeZip(bodyOf(...chunks))).arrayBuffer())];

test('a whole archive passes unchanged, however its end record is cut into chunks', async () => {
  const bytes = whole;
  assert.deepEqual(await read(bytes), bytes);
  for (let cut = 30; cut < bytes.length; cut += 1) {
    assert.deepEqual(await read(bytes.slice(0, cut), bytes.slice(cut)), bytes);
  }
  assert.deepEqual(await read(...bytes.map((byte) => [byte])), bytes);
});

test('an empty or broken archive fails instead of ending', async () => {
  const empty = [...end.slice(0, 8), ...Array<number>(14).fill(0)];
  for (const chunks of [
    [], [[]], [end], [empty], [end.slice(0, 21)], [whole.slice(0, -1)], [whole.slice(1)], [whole.slice(0, 20), whole.slice(21)],
    [[...whole, 0]], [Array<number>(100).fill(7)],
  ]) {
    await assert.rejects(read(...chunks));
  }
});

test('a reader that leaves ends the source', async () => {
  const cancelled = Promise.withResolvers<void>();
  const source = new ReadableStream<Uint8Array>({
    pull(controller) { controller.enqueue(new Uint8Array(100)); },
    cancel() { cancelled.resolve(); },
  });
  const reader = completeZip(source).getReader();
  await reader.read();
  await reader.cancel();
  await cancelled.promise;
});
