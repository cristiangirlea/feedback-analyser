import { cookies } from 'next/headers';
import { NextResponse } from 'next/server';
import { clientAddress } from '@/lib/address';
import { callApi, type ApiResult } from '@/lib/api';
import { SESSION_COOKIE } from '@/lib/config';
import { clearSessionCookie } from '@/lib/cookie';
import { draftProblem, readDecision, readEdit } from '@/lib/draft';
import { idFrom, isSameOrigin, json, readInput, refuseForeignOrigin } from '@/lib/http';
import { publicInvestigation } from '@/lib/investigation-shapes';
import { readIdentity } from '@/lib/session';

// The three fields and six quotes can exceed the usual form limit in UTF-8.
const DRAFT_BYTES = 24 * 1024;

function refused(result: Exclude<ApiResult, { kind: 'ok' }>) {
  const status = result.kind === 'unauthorised' ? 401 : result.kind === 'rate_limited' ? 429 : result.kind === 'rejected' ? result.status : 503;
  const response = json(draftProblem(result), status);
  if (result.kind === 'unauthorised') clearSessionCookie(response);
  if (result.kind === 'rate_limited' && result.retryAfter) response.headers.set('Retry-After', String(result.retryAfter));
  return response;
}

export async function POST(request: Request, { params }: { params: Promise<{ investigation: string; action: string }> }) {
  if (!isSameOrigin(request)) return refuseForeignOrigin();
  const { investigation, action } = await params;
  const id = idFrom(investigation);
  if (!id || !['draft', 'approve', 'reject'].includes(action)) return json({ message: 'Unknown action.' }, 404);
  const saving = action === 'draft';
  const input = await readInput(request, ['json'], saving ? DRAFT_BYTES : undefined);
  if (input instanceof NextResponse) return input;
  const token = (await cookies()).get(SESSION_COOKIE)?.value;
  const address = clientAddress(request.headers);
  if (!token) return refused({ kind: 'unauthorised' });
  const identity = await readIdentity(token, address);
  if (identity.kind !== 'ok') return refused(identity.kind === 'expired' ? { kind: 'unauthorised' } : identity);

  const parsed = saving ? readEdit(input.values) : null;
  if (parsed && 'problem' in parsed) return json(parsed.problem, 422);
  const body = parsed?.edit ?? readDecision(input.values);
  if (!body) return json({ message: 'Confirm the decision on the saved draft.' }, 422);
  const path = `/workspaces/${identity.workspaceId}/investigations/${id}/${action}`;
  const result = await callApi(saving ? 'PATCH' : 'POST', path, { token, address, json: body, rename: saving });
  if (result.kind !== 'ok') return refused(result);
  const run = publicInvestigation(result.body.data, id);
  const valid = parsed ? run?.status === 'awaiting_approval' && run.draft?.revision === body.revision + 1
    : run?.status === 'running' && run.decision === (action === 'approve' ? 'approved' : 'rejected') && run.draft?.revision === body.revision;
  if (result.status !== 200 || !valid) return refused({ kind: 'unreachable' });
  return json({ data: run });
}
