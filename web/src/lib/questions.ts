import { callApi } from './api.ts';
import type { Caller, Read } from './imports.ts';
import { questionList } from './question-shapes.ts';

type History = NonNullable<ReturnType<typeof questionList>>;

export async function readQuestions(caller: Caller, cursor?: string): Promise<Read<History> | { kind: 'invalid' }> {
  const query = cursor ? `?cursor=${encodeURIComponent(cursor)}` : '';
  const result = await callApi('GET', `/workspaces/${caller.workspaceId}/questions${query}`, caller);
  if (result.kind === 'unauthorised') return { kind: 'expired' };
  if (result.kind === 'rate_limited' || result.kind === 'unreachable') return result;
  if (result.kind === 'rejected') {
    if (result.status === 403) return { kind: 'forbidden' };
    if (result.status === 422) return { kind: 'invalid' };
  } else if (result.status === 200) {
    const page = questionList(result.body);
    if (page) return { kind: 'ok', value: page };
  }
  return { kind: 'unreachable' };
}
