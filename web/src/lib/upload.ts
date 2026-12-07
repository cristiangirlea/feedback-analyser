// What an upload request must look like before a byte of it is handed on.
export const DEFAULT_UPLOAD_MAX_BYTES = 20 * 1024 * 1024;
// Room for the multipart boundaries and headers around the file.
export const MULTIPART_OVERHEAD_BYTES = 64 * 1024;

export function uploadMaxBytes(value: string | undefined = process.env.UPLOAD_MAX_BYTES): number {
  const bytes = Number(value);
  return Number.isSafeInteger(bytes) && bytes > 0 ? bytes : DEFAULT_UPLOAD_MAX_BYTES;
}

export type UploadCheck = { ok: true; length: number } | { ok: false; status: 411 | 413 | 415 };

// A multipart form with a declared length within the limit; anything else is refused unread.
export function checkUpload(contentType: string | null, contentLength: string | null, maxBytes: number): UploadCheck {
  const type = (contentType ?? '').split(';')[0].trim().toLowerCase();
  if (type !== 'multipart/form-data' || !/;\s*boundary=/i.test(contentType ?? '')) return { ok: false, status: 415 };
  if (contentLength === null || !/^[0-9]{1,15}$/.test(contentLength)) return { ok: false, status: 411 };
  const length = Number(contentLength);
  if (length > maxBytes + MULTIPART_OVERHEAD_BYTES) return { ok: false, status: 413 };
  return { ok: true, length };
}

/**
 * The same stream, cut off with an error once it has carried more than it declared: a client
 * cannot send more than the limit by declaring less.
 */
export function bounded(body: ReadableStream<Uint8Array>, limit: number): ReadableStream<Uint8Array> {
  let seen = 0;
  return body.pipeThrough(
    new TransformStream<Uint8Array, Uint8Array>({
      transform(chunk, controller) {
        seen += chunk.byteLength;
        if (seen > limit) {
          controller.error(new Error('the body is longer than it declared'));
          return;
        }
        controller.enqueue(chunk);
      },
    }),
  );
}
