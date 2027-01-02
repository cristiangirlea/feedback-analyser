import { NextResponse } from 'next/server';
import { callerOf, signedOut, withCode } from '@/lib/action';
import { download } from '@/lib/api';
import { json, see } from '@/lib/http';
import { FORBIDDEN_TEXT } from '@/lib/messages';
import { completeZip } from '@/lib/zip';

export async function GET(request: Request, { params }: { params: Promise<{ workspace: string }> }) {
  const back = '/workspaces#export';
  const caller = await callerOf(request, back);
  if (caller instanceof NextResponse) return caller;
  const id = caller.workspaceId;
  if ((await params).workspace !== String(id)) return see(withCode(back, 'export-changed'));

  const response = await download(`/workspaces/${id}/export`, caller, request);
  const unavailable = () => see(withCode(back, 'unreachable'));
  if (!(response instanceof Response)) {
    if (response.kind === 'unauthorised') return signedOut();
    if (response.kind === 'rate_limited') return see(withCode(back, 'rate', response.retryAfter));
    if (response.kind === 'rejected') {
      if (response.status === 403) return json({ message: FORBIDDEN_TEXT }, 403);
      if (response.status === 409) return see(withCode(back, 'export-busy'));
    }
    return unavailable();
  }

  const disposition = response.headers.get('Content-Disposition') ?? '';
  const filename = /^attachment; filename="workspace-([1-9]\d*)-\d{4}-\d{2}-\d{2}\.zip"$/.exec(disposition);
  if (filename?.[1] !== String(id) || response.headers.get('Content-Type') !== 'application/zip' ||
      (!response.body && request.method !== 'HEAD')) {
    await response.body?.cancel();
    return unavailable();
  }
  return new Response(response.body && completeZip(response.body), {
    headers: {
      'Content-Type': 'application/zip', 'Content-Disposition': disposition,
      'Cache-Control': 'private, no-store, no-cache, max-age=0', 'X-Content-Type-Options': 'nosniff',
    },
  });
}
