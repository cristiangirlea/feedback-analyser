import { NextResponse } from 'next/server';
import { callerOf, signedOut, withCode } from '@/lib/action';
import { download } from '@/lib/api';
import { idFrom, json, see } from '@/lib/http';
import { FORBIDDEN_TEXT } from '@/lib/messages';

export async function GET(request: Request, { params }: { params: Promise<{ investigation: string }> }) {
  const id = idFrom((await params).investigation);
  const format = new URL(request.url).searchParams.get('format') ?? 'json';
  const missing = () => json({ message: 'This investigation does not exist.' }, 404);
  if (!id) return missing();
  if (format !== 'json' && format !== 'markdown') return json({ message: 'Choose Markdown or JSON.' }, 422);
  const back = `/investigations/${id}`;
  const caller = await callerOf(request, back);
  if (caller instanceof NextResponse) return caller;
  const response = await download(`/workspaces/${caller.workspaceId}/investigations/${id}/export?format=${format}`, caller);
  const unavailable = () => see(withCode(back, 'unreachable'));
  if (!(response instanceof Response)) {
    if (response.kind === 'unauthorised') return signedOut();
    if (response.kind === 'rate_limited') return see(withCode(back, 'rate', response.retryAfter));
    if (response.kind === 'rejected') {
      if (response.status === 404) return missing();
      if (response.status === 403) return json({ message: FORBIDDEN_TEXT }, 403);
      if (response.status === 409 && response.body.code === 'not_approved') return json({ message: 'This draft is not approved.' }, 409);
    }
    return unavailable();
  }
  const headers = new Headers();
  for (const name of ['Content-Type', 'Content-Disposition', 'Cache-Control', 'X-Content-Type-Options']) {
    headers.set(name, response.headers.get(name) ?? '');
  }
  const filename = `investigation-${id}.${format === 'json' ? 'json' : 'md'}`;
  const contentType = format === 'json' ? 'application/json' : 'text/markdown';
  const cache = headers.get('Cache-Control')?.split(',').map((item) => item.trim());
  if (!response.body || headers.get('Content-Type')?.split(';')[0] !== contentType ||
      headers.get('Content-Disposition') !== `attachment; filename="${filename}"` ||
      headers.get('X-Content-Type-Options') !== 'nosniff' ||
      !['private', 'no-store', 'no-cache', 'max-age=0'].every((item) => cache?.includes(item))) return unavailable();
  return new Response(response.body, { headers });
}
