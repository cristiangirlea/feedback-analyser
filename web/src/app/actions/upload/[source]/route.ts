import { NextResponse } from 'next/server';
import { callerOf, refusal, withCode } from '@/lib/action';
import { forwardUpload } from '@/lib/api';
import { idFrom, isSameOrigin, json, refuseForeignOrigin, see } from '@/lib/http';
import { publicImport } from '@/lib/import-shapes';
import { MULTIPART_OVERHEAD_BYTES, bounded, checkUpload, uploadMaxBytes } from '@/lib/upload';

/**
 * One file for a source. The body is handed to the API as the stream it arrives as: it is not
 * parsed here and not held in memory, and what kind of file it is, is for the API to find out.
 * The proxy file leaves this route alone, because it would hold the body to read it.
 */
export async function POST(request: Request, { params }: { params: Promise<{ source: string }> }) {
  if (!isSameOrigin(request)) return refuseForeignOrigin();

  const sourceId = idFrom((await params).source);
  if (sourceId === null) return see(withCode('/sources', 'missing'));
  const back = `/sources/${sourceId}/upload`;

  const limit = uploadMaxBytes();
  const checked = checkUpload(request.headers.get('content-type'), request.headers.get('content-length'), limit);
  if (!checked.ok) {
    if (checked.status === 413) return see(withCode(back, 'too-large'));
    return json({ error: 'upload', message: 'This kind of request is not accepted here.' }, checked.status);
  }
  if (!request.body) return see(withCode(back, 'file'));

  const caller = await callerOf(request, back);
  if (caller instanceof NextResponse) return caller;

  const result = await forwardUpload(`/workspaces/${caller.workspaceId}/sources/${sourceId}/imports`, {
    token: caller.token,
    address: caller.address,
    contentType: request.headers.get('content-type') ?? '',
    length: checked.length,
    body: bounded(request.body, Math.min(checked.length, limit + MULTIPART_OVERHEAD_BYTES)),
  });

  if (result.kind === 'ok') {
    const created = publicImport(result.body.data);
    if (!created) return see(withCode(back, 'unreachable'));
    // A file this source has had before is answered with its earlier import.
    if (created.status !== 'uploaded') return see(`/imports/${created.id}?notice=same-file`);
    return see(`/imports/${created.id}/mapping`);
  }

  const refused = refusal(result, back);
  if (refused) return refused;
  if (result.kind !== 'rejected') return see(withCode(back, 'unreachable'));

  if (result.status === 404) return see(withCode('/sources', 'missing'));
  if (result.status === 413) return see(withCode(back, 'too-large'));
  if (result.status === 422) {
    // The API's reason code decides the message; its words are not handed on.
    const reason = result.body.reason;
    const code = reason === 'column_name_invalid' ? 'names' : reason === 'invalid_json' ? 'json' : reason === 'delimiter_unclear' ? 'delimiter' : reason === 'no_columns' || reason === 'too_many_columns' ? 'columns' : 'file';
    return see(withCode(back, code));
  }
  return see(withCode(back, 'unreachable'));
}
