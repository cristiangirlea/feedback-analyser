import { NextResponse } from 'next/server';
import { callerOf } from '@/lib/action';
import { clearSessionCookie } from '@/lib/cookie';
import { ERASE_PAGE, afterErase, eraseWorkspace } from '@/lib/erase';
import { isSameOrigin, readInput, refuseForeignOrigin, see } from '@/lib/http';

export async function POST(request: Request) {
  if (!isSameOrigin(request)) return refuseForeignOrigin();
  const input = await readInput(request, ['form']);
  if (input instanceof NextResponse) return input;
  const caller = await callerOf(request, ERASE_PAGE);
  if (caller instanceof NextResponse) return caller;

  const outcome = afterErase(await eraseWorkspace(caller, input.values));
  const response = see(outcome.location);
  if (outcome.clear) clearSessionCookie(response);
  return response;
}
