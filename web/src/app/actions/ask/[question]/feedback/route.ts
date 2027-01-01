import { NextResponse } from 'next/server';
import { callerOf, refusal, withCode } from '@/lib/action';
import { callApi } from '@/lib/api';
import { askCode, readRating } from '@/lib/ask';
import { idFrom, isSameOrigin, readInput, refuseForeignOrigin, see } from '@/lib/http';
import { publicQuestion } from '@/lib/question-shapes';

export async function POST(request: Request, { params }: { params: Promise<{ question: string }> }) {
  if (!isSameOrigin(request)) return refuseForeignOrigin();
  const input = await readInput(request, ['form']);
  if (input instanceof NextResponse) return input;
  const id = idFrom((await params).question);
  if (!id) return see('/ask');
  const back = `/ask/${id}`;
  const caller = await callerOf(request, back);
  if (caller instanceof NextResponse) return caller;

  const body = readRating(input.values);
  if (!body) return see(withCode(back, 'invalid_feedback'));
  const result = await callApi('PUT', `/workspaces/${caller.workspaceId}/questions/${id}/feedback`, { ...caller, json: body });
  if (result.kind === 'ok') {
    const question = publicQuestion(result.body.data, id);
    if (result.status === 200 && question?.feedback === body.feedback) return see(`${back}#rating`);
  } else {
    const refused = refusal(result, back);
    if (refused) return refused;
    if (result.kind === 'rejected' && result.status === 404) return see(back);
    if (askCode(result) === 'invalid_feedback') return see(withCode(back, 'invalid_feedback'));
  }
  return see(withCode(back, 'unreachable'));
}
