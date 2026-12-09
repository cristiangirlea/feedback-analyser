import { NextResponse } from 'next/server';
import { callerOf, refusal, withCode } from './action';
import { callApi } from './api';
import { afterHold, type HoldAction } from './hold';
import { holdId } from './import-shapes';
import { idFrom, isSameOrigin, readInput, refuseForeignOrigin, see } from './http';

// The skip and resume buttons of a held import: one form post each, answered with a redirect to the import's page.
export async function postHoldAction(request: Request, params: Promise<{ import: string }>, action: HoldAction): Promise<NextResponse> {
  if (!isSameOrigin(request)) return refuseForeignOrigin();
  const input = await readInput(request, ['form']);
  if (input instanceof NextResponse) return input;

  const importId = idFrom((await params).import);
  if (importId === null) return see(withCode('/sources', 'missing'));
  const back = `/imports/${importId}`;

  const caller = await callerOf(request, back);
  if (caller instanceof NextResponse) return caller;

  // The hold the page showed: without it, nobody can tell which hold the press was meant for.
  const hold = holdId(input.values.hold);
  if (hold === null) return see(withCode(back, 'changed'));

  const result = await callApi('POST', `/workspaces/${caller.workspaceId}/imports/${importId}/${action}`, {
    token: caller.token,
    address: caller.address,
    json: { hold },
  });
  if (result.kind !== 'ok') {
    const refused = refusal(result, back);
    if (refused) return refused;
  }
  return see(afterHold(result, importId, action));
}
