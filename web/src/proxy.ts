import { NextResponse, type NextRequest } from 'next/server';
import { clientAddress } from '@/lib/address';
import { callApi } from '@/lib/api';
import { SESSION_COOKIE, siteOrigin } from '@/lib/config';
import { clearSessionCookie } from '@/lib/cookie';
import { REQUEST_QUERY_HEADER, entryQuery } from '@/lib/request-query';
import { FIXED_HEADERS, noncePolicy } from '@/lib/security-headers';

function secure(response: NextResponse, policy: string): NextResponse {
  response.headers.set('Content-Security-Policy', policy);
  for (const { key, value } of FIXED_HEADERS) response.headers.set(key, value);
  return response;
}

// Pages only: handlers under /session answer for themselves, and files need no session.
function isPageRequest(request: NextRequest): boolean {
  const path = request.nextUrl.pathname;
  return (request.method === 'GET' || request.method === 'HEAD') && !path.startsWith('/_next/') && !path.startsWith('/session/');
}

// Runs on every request: a fresh nonce per response, and the same headers on every page.
export async function proxy(request: NextRequest) {
  const nonce = btoa(crypto.randomUUID());
  const policy = noncePolicy(nonce, process.env.NODE_ENV === 'development');

  // A page cannot clear a cookie, so a token the API no longer accepts is cleared here, in the
  // response to the request that found it out.
  const token = request.cookies.get(SESSION_COOKIE)?.value;
  if (token && isPageRequest(request)) {
    const result = await callApi('GET', '/me', { token, address: clientAddress(request.headers) });
    if (result.kind === 'unauthorised') {
      const response = NextResponse.redirect(new URL('/login?expired=1', siteOrigin()), 303);
      response.headers.set('Cache-Control', 'no-store');
      clearSessionCookie(response);
      return secure(response, policy);
    }
  }

  const requestHeaders = new Headers(request.headers);
  requestHeaders.set('x-nonce', nonce);
  requestHeaders.set('Content-Security-Policy', policy);
  // Always set here, so a page never reads one a client wrote. Without the entry (`next dev`) the
  // framework's own writing of the query is the closest there is.
  requestHeaders.set(REQUEST_QUERY_HEADER, entryQuery(request.headers) ?? request.nextUrl.search.slice(1));

  return secure(NextResponse.next({ request: { headers: requestHeaders } }), policy);
}

// Every request but an upload: the proxy would hold a request's body to read it, and a file is
// handed to the API as a stream. The production entry sets the fixed headers on that answer too.
export const config = {
  matcher: '/((?!actions/upload/).*)',
};
