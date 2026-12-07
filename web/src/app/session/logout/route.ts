import { cookies } from 'next/headers';
import { NextResponse } from 'next/server';
import { clientAddress } from '@/lib/address';
import { callApi } from '@/lib/api';
import { SESSION_COOKIE } from '@/lib/config';
import { clearSessionCookie } from '@/lib/cookie';
import { isSameOrigin, readInput, refuseForeignOrigin, see } from '@/lib/http';

export async function POST(request: Request) {
  if (!isSameOrigin(request)) return refuseForeignOrigin();
  const input = await readInput(request, ['form']);
  if (input instanceof NextResponse) return input;

  const token = (await cookies()).get(SESSION_COOKIE)?.value;
  // A token the API no longer knows is already signed out there.
  let revoked = true;
  if (token) {
    const result = await callApi('POST', '/logout', { token, address: clientAddress(request.headers) });
    revoked = result.kind === 'ok' || result.kind === 'unauthorised';
  }

  // The browser is signed out whatever the API answered; the page says when the token lives on there.
  const response = see(revoked ? '/login' : '/login?notice=unrevoked');
  clearSessionCookie(response);
  return response;
}
