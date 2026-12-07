import { cookies } from 'next/headers';
import type { NextResponse } from 'next/server';
import { clientAddress } from './address';
import type { ApiResult } from './api';
import { SESSION_COOKIE } from './config';
import { clearSessionCookie } from './cookie';
import { see } from './http';
import type { Caller } from './imports';
import { readIdentity } from './session';

// The response to the request that found out the token is refused: it clears the cookie.
export function signedOut(): NextResponse {
  const response = see('/login?expired=1');
  clearSessionCookie(response);
  return response;
}

/**
 * Who a handler acts for: the token of the cookie and the workspace the API says it is bound
 * to. Otherwise the redirect that says why not; `back` is the page the form came from.
 */
export async function callerOf(request: Request, back: string): Promise<Caller | NextResponse> {
  const address = clientAddress(request.headers);
  const token = (await cookies()).get(SESSION_COOKIE)?.value;
  if (!token) return see('/login');

  const identity = await readIdentity(token, address);
  if (identity.kind === 'expired') return signedOut();
  if (identity.kind === 'rate_limited') return see(withCode(back, 'rate', identity.retryAfter));
  if (identity.kind === 'unreachable') return see(withCode(back, 'unreachable'));

  return { token, address, workspaceId: identity.workspaceId };
}

export function withCode(path: string, code: string, wait?: number): string {
  const query = new URLSearchParams({ error: code });
  if (wait !== undefined) query.set('wait', String(wait));
  return `${path}${path.includes('?') ? '&' : '?'}${query.toString()}`;
}

// What every handler does with an answer that is not a success, before its own cases.
export function refusal(result: Exclude<ApiResult, { kind: 'ok' }>, back: string): NextResponse | null {
  if (result.kind === 'unauthorised') return signedOut();
  if (result.kind === 'rate_limited') return see(withCode(back, 'rate', result.retryAfter));
  if (result.kind === 'unreachable') return see(withCode(back, 'unreachable'));
  if (result.status === 403) return see(withCode(back, 'forbidden'));
  return null;
}
