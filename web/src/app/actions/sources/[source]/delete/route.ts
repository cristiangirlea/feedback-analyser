import { NextResponse } from 'next/server';
import { callerOf, refusal, withCode } from '@/lib/action';
import { callApi } from '@/lib/api';
import { idFrom, isSameOrigin, readInput, refuseForeignOrigin, see } from '@/lib/http';

// Deletes a source with everything that hangs from it; the form's tick box is the confirmation.
export async function POST(request: Request, { params }: { params: Promise<{ source: string }> }) {
  if (!isSameOrigin(request)) return refuseForeignOrigin();
  const input = await readInput(request, ['form']);
  if (input instanceof NextResponse) return input;

  const sourceId = idFrom((await params).source);
  if (sourceId === null) return see(withCode('/sources', 'missing'));
  const back = `/sources/${sourceId}/delete`;

  const caller = await callerOf(request, back);
  if (caller instanceof NextResponse) return caller;

  if (input.values.confirm !== 'yes') return see(withCode(back, 'confirm'));

  const result = await callApi('DELETE', `/workspaces/${caller.workspaceId}/sources/${sourceId}`, { token: caller.token, address: caller.address });
  if (result.kind === 'ok') return see('/sources?notice=deleted');
  if (result.kind === 'rejected' && result.status === 404) return see(withCode('/sources', 'missing'));

  return refusal(result, back) ?? see(withCode(back, 'unreachable'));
}
