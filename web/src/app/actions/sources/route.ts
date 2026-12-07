import { NextResponse } from 'next/server';
import { callerOf, refusal, withCode } from '@/lib/action';
import { callApi } from '@/lib/api';
import { isSameOrigin, readInput, refuseForeignOrigin, see } from '@/lib/http';

const BACK = '/sources';

// Creates a source in the workspace of the session.
export async function POST(request: Request) {
  if (!isSameOrigin(request)) return refuseForeignOrigin();
  const input = await readInput(request, ['form']);
  if (input instanceof NextResponse) return input;

  const caller = await callerOf(request, BACK);
  if (caller instanceof NextResponse) return caller;

  const { name } = input.values;
  if (typeof name !== 'string' || name.trim() === '') return see(withCode(BACK, 'name'));

  const result = await callApi('POST', `/workspaces/${caller.workspaceId}/sources`, { token: caller.token, address: caller.address, json: { name } });
  if (result.kind === 'ok') return see('/sources?notice=created');

  return refusal(result, BACK) ?? see(withCode(BACK, result.kind === 'rejected' && result.status === 422 ? 'name' : 'unreachable'));
}
