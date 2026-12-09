import { cookies } from 'next/headers';
import { NextResponse } from 'next/server';
import { withCode } from '@/lib/action';
import { clientAddress } from '@/lib/address';
import { callApi } from '@/lib/api';
import { SESSION_COOKIE } from '@/lib/config';
import { clearSessionCookie, setSessionCookie } from '@/lib/cookie';
import { idFrom, isSameOrigin, readInput, refuseForeignOrigin, see } from '@/lib/http';
import { readIdentity } from '@/lib/session';
import { signIn } from '@/lib/signin';

// The API issues a token for one workspace at a time and only at sign-in, so switching asks for the password again.
export async function POST(request: Request) {
  if (!isSameOrigin(request)) return refuseForeignOrigin();
  const input = await readInput(request, ['form']);
  if (input instanceof NextResponse) return input;

  const address = clientAddress(request.headers);
  const token = (await cookies()).get(SESSION_COOKIE)?.value;
  if (!token) return see('/login');

  const identity = await readIdentity(token, address);
  if (identity.kind === 'expired') {
    const response = see('/login?expired=1');
    clearSessionCookie(response);
    return response;
  }
  if (identity.kind === 'rate_limited') return see(withCode('/workspaces', 'rate', identity.retryAfter));
  if (identity.kind === 'unreachable') return see('/workspaces?error=unreachable');

  // Whether the workspace is one of the person's is the API's answer at sign-in, not a list read here.
  const workspaceId = idFrom(input.values.workspace_id);
  if (workspaceId === null) return see('/workspaces?error=workspace');
  const { password } = input.values;
  if (typeof password !== 'string' || password === '') return see(`/workspaces?error=password&to=${workspaceId}`);

  const outcome = await signIn({ email: identity.user.email, password, workspaceId }, address);
  if (outcome.kind === 'rate') return see(withCode(`/workspaces?to=${workspaceId}`, 'rate', outcome.retryAfter));
  if (outcome.kind === 'choose') return see('/workspaces?error=workspace');
  if (outcome.kind === 'problem') {
    const code = outcome.codes[0];
    if (code === 'credentials') return see(`/workspaces?error=credentials&to=${workspaceId}`);
    if (code === 'workspace' || code === 'no-workspace') return see('/workspaces?error=workspace');
    if (code === 'password-invalid') return see(`/workspaces?error=password&to=${workspaceId}`);
    return see(`/workspaces?error=unreachable&to=${workspaceId}`);
  }

  // All or nothing: the new token is used only once the old one is known to be revoked.
  const revoked = await callApi('POST', '/logout', { token, address });
  if (revoked.kind !== 'ok' && revoked.kind !== 'unauthorised') {
    // The person is told when the new token could not be withdrawn either: it may still be live.
    const withdrawn = await callApi('POST', '/logout', { token: outcome.token, address });
    const code = withdrawn.kind === 'ok' || withdrawn.kind === 'unauthorised' ? 'switch' : 'switch-live';
    return see(`/workspaces?error=${code}&to=${workspaceId}`);
  }

  const response = see('/');
  await setSessionCookie(response, outcome.token, outcome.workspace.id, address);
  return response;
}
