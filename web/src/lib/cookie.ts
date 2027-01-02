import type { NextResponse } from 'next/server';
import { callApi } from './api';
import { SESSION_COOKIE, cookieSecure, fallbackSessionSeconds } from './config';
import { record } from './shape';

const TOKEN_PAGES = 10;

// The token's own expiry comes from the API's list of the person's tokens, matched by prefix.
async function tokenLifetimeSeconds(token: string, workspaceId: number, address: string | undefined): Promise<number> {
  const prefix = token.split('_').slice(0, 2).join('_');
  let cursor: string | null = null;
  for (let page = 0; page < TOKEN_PAGES; page += 1) {
    // No page size is asked for: the API's own default is always within its maximum.
    const query: string = cursor ? `?cursor=${encodeURIComponent(cursor)}` : '';
    const result = await callApi('GET', `/workspaces/${workspaceId}/tokens${query}`, { token, address });
    if (result.kind !== 'ok' || !Array.isArray(result.body.data)) break;
    const found = result.body.data.map(record).find((entry) => entry?.prefix === prefix);
    if (found) {
      const seconds = typeof found.expires_at === 'string' ? Math.floor((Date.parse(found.expires_at) - Date.now()) / 1000) : NaN;
      return Number.isFinite(seconds) && seconds > 0 ? seconds : fallbackSessionSeconds();
    }
    const next = record(result.body.meta)?.next_cursor;
    cursor = typeof next === 'string' && next !== '' ? next : null;
    if (!cursor) break;
  }
  return fallbackSessionSeconds();
}

export async function setSessionCookie(response: NextResponse, token: string, workspaceId: number, address: string | undefined): Promise<void> {
  response.cookies.set(SESSION_COOKIE, token, {
    httpOnly: true,
    secure: cookieSecure(),
    sameSite: 'strict',
    path: '/',
    maxAge: await tokenLifetimeSeconds(token, workspaceId, address),
  });
}

// Called from two places only: sign-out, and the response that saw the API answer 401 for this token.
// Asking is the exception: after its long wait the cookie can hold a newer session.
export function clearSessionCookie(response: NextResponse): void {
  response.cookies.set(SESSION_COOKIE, '', {
    httpOnly: true,
    secure: cookieSecure(),
    sameSite: 'strict',
    path: '/',
    maxAge: 0,
  });
}
