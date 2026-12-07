import assert from 'node:assert/strict';
import { test } from 'node:test';
import { DEFAULT_UPLOAD_MAX_BYTES, MULTIPART_OVERHEAD_BYTES, bounded, checkUpload, uploadMaxBytes } from './upload.ts';

const MULTIPART = 'multipart/form-data; boundary=----x';

test('the upload limit is the setting when it is a positive whole number, and the default otherwise', () => {
  assert.equal(uploadMaxBytes('1048576'), 1048576);
  for (const value of [undefined, '', '0', '-5', '1.5', 'ten', '1e3x']) {
    assert.equal(uploadMaxBytes(value), DEFAULT_UPLOAD_MAX_BYTES, String(value));
  }
});

test('an upload is a multipart form with a declared length within the limit', () => {
  assert.deepEqual(checkUpload(MULTIPART, '1000', 2000), { ok: true, length: 1000 });
  assert.deepEqual(checkUpload('Multipart/Form-Data; boundary=y', String(2000 + MULTIPART_OVERHEAD_BYTES), 2000), { ok: true, length: 2000 + MULTIPART_OVERHEAD_BYTES });
});

test('anything else is refused before a byte is read', () => {
  assert.deepEqual(checkUpload(MULTIPART, String(2001 + MULTIPART_OVERHEAD_BYTES), 2000), { ok: false, status: 413 });
  for (const length of [null, '', '-1', '1e3', '12 ', 'many']) {
    assert.deepEqual(checkUpload(MULTIPART, length, 2000), { ok: false, status: 411 }, String(length));
  }
  for (const type of [null, '', 'application/json', 'application/x-www-form-urlencoded', 'text/csv', 'multipart/form-data', 'multipart/mixed; boundary=x']) {
    assert.deepEqual(checkUpload(type, '10', 2000), { ok: false, status: 415 }, String(type));
  }
});

function streamOf(...chunks: number[]): ReadableStream<Uint8Array> {
  return new ReadableStream({
    start(controller) {
      for (const size of chunks) controller.enqueue(new Uint8Array(size));
      controller.close();
    },
  });
}

async function drain(stream: ReadableStream<Uint8Array>): Promise<number> {
  const reader = stream.getReader();
  let seen = 0;
  for (;;) {
    const { done, value } = await reader.read();
    if (done) return seen;
    seen += value.byteLength;
  }
}

test('a body within what it declared passes through whole', async () => {
  assert.equal(await drain(bounded(streamOf(400, 600), 1000)), 1000);
});

test('a body longer than it declared is cut off with an error', async () => {
  await assert.rejects(drain(bounded(streamOf(400, 600, 1), 1000)));
});
