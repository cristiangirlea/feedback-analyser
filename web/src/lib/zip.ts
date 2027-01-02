const END_BYTES = 22;
const END_RECORD = 0x06054b50;

// The end record names the directory before it: its place and size must add up to the bytes sent.
function endsWhole(end: Uint8Array, sent: number): boolean {
  if (end.length < END_BYTES) return false;
  const view = new DataView(end.buffer, end.byteOffset, END_BYTES);
  const files = view.getUint16(10, true);
  return view.getUint32(0, true) === END_RECORD && files > 0 && view.getUint32(12, true) + view.getUint32(16, true) === sent;
}

// The API can only stop sending when an export breaks off, so a missing end is the one sign of it.
export function completeZip(body: ReadableStream<Uint8Array>): ReadableStream<Uint8Array> {
  let held = new Uint8Array(0);
  let sent = 0;
  return body.pipeThrough(new TransformStream<Uint8Array, Uint8Array>({
    transform(chunk, controller) {
      const bytes = new Uint8Array(held.length + chunk.length);
      bytes.set(held);
      bytes.set(chunk, held.length);
      const ready = Math.max(0, bytes.length - END_BYTES);
      if (ready > 0) controller.enqueue(bytes.subarray(0, ready));
      sent += ready;
      held = bytes.slice(ready);
    },
    flush(controller) {
      if (!endsWhole(held, sent)) {
        controller.error(new Error('The export broke off.'));
        return;
      }
      controller.enqueue(held);
    },
  }));
}
