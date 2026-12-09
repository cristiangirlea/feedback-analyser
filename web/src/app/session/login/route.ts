import { NextResponse } from 'next/server';
import { clientAddress } from '@/lib/address';
import { setSessionCookie } from '@/lib/cookie';
import { withCode } from '@/lib/action';
import { idFrom, isSameOrigin, json, readInput, refuseForeignOrigin, see } from '@/lib/http';
import { CHOOSE_WORKSPACE_TEXT, SIGN_IN_PROBLEMS, rateLimitText, type Field, type SignInCode } from '@/lib/messages';
import { signIn, type SignInOutcome } from '@/lib/signin';

const STATUS: Partial<Record<SignInCode, number>> = { credentials: 401, 'no-workspace': 403, unreachable: 503 };

// The scripted call: an answer in JSON, every word of it written here.
function scripted(outcome: Exclude<SignInOutcome, { kind: 'ok' }>): NextResponse {
  if (outcome.kind === 'rate') {
    const { retryAfter } = outcome;
    const headers: Record<string, string> = retryAfter === null ? {} : { 'Retry-After': String(retryAfter) };
    return json({ error: 'rate_limited', retryAfter, message: rateLimitText(retryAfter) }, 429, headers);
  }
  if (outcome.kind === 'choose') {
    return json({ error: 'workspace', workspaces: outcome.workspaces, message: CHOOSE_WORKSPACE_TEXT }, 422);
  }
  const fields: Partial<Record<Field, string>> = {};
  for (const code of outcome.codes) {
    const problem = SIGN_IN_PROBLEMS[code];
    if ('field' in problem) fields[problem.field] ??= problem.text;
  }
  if (Object.keys(fields).length > 0) return json({ error: 'field', fields }, 422);
  const code = outcome.codes[0];
  return json({ error: code, message: SIGN_IN_PROBLEMS[code].text }, STATUS[code] ?? 503);
}

// An ordinary form post: a redirect to the sign-in page, which shows the problem named in its address.
function posted(outcome: Exclude<SignInOutcome, { kind: 'ok' }>): NextResponse {
  if (outcome.kind === 'rate') return see(withCode('/login', 'rate', outcome.retryAfter));
  if (outcome.kind === 'choose') return see('/login?error=workspace');
  return see(`/login?error=${outcome.codes[0]}`);
}

export async function POST(request: Request) {
  if (!isSameOrigin(request)) return refuseForeignOrigin();
  const input = await readInput(request, ['json', 'form']);
  if (input instanceof NextResponse) return input;

  const address = clientAddress(request.headers);
  const { email, password, workspace_id: workspace } = input.values;
  const workspaceId = idFrom(workspace);
  const outcome: SignInOutcome =
    workspace !== undefined && workspace !== '' && workspaceId === null
      ? { kind: 'problem', codes: ['workspace'] }
      : await signIn({ email, password, workspaceId }, address);

  if (outcome.kind !== 'ok') return input.kind === 'json' ? scripted(outcome) : posted(outcome);

  const response = input.kind === 'json' ? json({ ok: true }) : see('/');
  await setSessionCookie(response, outcome.token, outcome.workspace.id, address);
  return response;
}
