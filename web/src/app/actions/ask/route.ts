import { cookies } from 'next/headers';
import { NextResponse } from 'next/server';
import { signedOut, withCode } from '@/lib/action';
import { clientAddress } from '@/lib/address';
import { callApi } from '@/lib/api';
import { askCode, readAsk } from '@/lib/ask';
import { SESSION_COOKIE } from '@/lib/config';
import { clearSessionCookie } from '@/lib/cookie';
import { idFrom, isSameOrigin, json, readInput, refuseForeignOrigin, see } from '@/lib/http';
import { publicQuestion } from '@/lib/question-shapes';
import { readIdentity } from '@/lib/session';

// Five labels and a question can expand to twelve bytes per character in a form post.
const ASK_BYTES = 32 * 1024;

export async function POST(request: Request) {
  if (!isSameOrigin(request)) return refuseForeignOrigin();
  const input = await readInput(request, ['form'], ASK_BYTES);
  if (input instanceof NextResponse) return input;
  const interactive = request.headers.get('accept') === 'application/json';
  function failed(code: string, status: number, wait: number | null = null) {
    if (!interactive && code === 'expired') return signedOut();
    const response = interactive ? json({ code, wait }, status) : see(withCode('/ask', code, wait));
    if (code === 'expired') clearSessionCookie(response);
    if (wait) response.headers.set('Retry-After', String(wait));
    return response;
  }

  const token = (await cookies()).get(SESSION_COOKIE)?.value;
  const address = clientAddress(request.headers);
  if (!token) return failed('expired', 401);
  const identity = await readIdentity(token, address);
  if (identity.kind === 'expired') return failed('expired', 401);
  if (identity.kind === 'rate_limited') return failed('rate', 429, identity.retryAfter);
  if (identity.kind === 'unreachable') return failed('unreachable', 503);
  if (idFrom(input.values.workspace) !== identity.workspaceId) return failed('changed', 409);

  const body = readAsk(input.values);
  if (!body) {
    const text = input.values.question;
    return failed(typeof text === 'string' && text.trim() && !text.includes('\0') ? 'invalid_fields' : 'invalid_question', 422);
  }
  const result = await callApi('POST', `/workspaces/${identity.workspaceId}/questions`, { token, address, json: body });
  if (result.kind === 'ok') {
    const question = publicQuestion(result.body.data);
    if (result.status !== 201 || !question) return failed('disconnected', 503);
    return interactive ? json({ id: question.id }, 201) : see(`/ask/${question.id}`);
  }
  if (result.kind === 'unauthorised') {
    // The cookie stays: during the long wait another tab can have put a newer session in it.
    return interactive ? json({ code: 'expired', wait: null }, 401) : see('/login?expired=1');
  }
  if (result.kind === 'rate_limited') return failed('rate', 429, result.retryAfter);
  const code = askCode(result);
  return failed(code, result.kind === 'rejected' ? result.status : 503, code === 'ask_busy' ? 5 : null);
}
