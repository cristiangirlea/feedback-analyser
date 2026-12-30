import { NextResponse } from 'next/server';
import { callerOf, refusal, signedOut, withCode } from '@/lib/action';
import { callApi } from '@/lib/api';
import { idFrom, isSameOrigin, readInput, refuseForeignOrigin, see } from '@/lib/http';
import { ACTIONS, destination, editProblem, groupCount, selectedGroups } from '@/lib/theme-edits';
import { preview } from '@/lib/themes';

export async function POST(request: Request, { params }: { params: Promise<{ theme: string; action: string }> }) {
  if (!isSameOrigin(request)) return refuseForeignOrigin();
  const input = await readInput(request, ['form']);
  if (input instanceof NextResponse) return input;

  const route = await params;
  const id = idFrom(route.theme);
  const action = ACTIONS.find((name) => name === route.action);
  if (!id || !action) return see(withCode('/themes', 'missing'));
  const path = `/themes/${id}`;
  const back = action === 'rename' ? path + '?rename=1' : path;
  const caller = await callerOf(request, back);
  if (caller instanceof NextResponse) return caller;

  const values = input.values;
  const version = idFrom(values.version);
  if (!version) return see(withCode(back, 'invalid_id'));
  const json: Record<string, unknown> = { version };
  let suggestion: number | undefined;
  if (action === 'archive' || action === 'merge' || action === 'split') {
    if (values.confirm !== 'yes') return see(withCode(back, 'confirm'));
  }
  if ((action === 'merge' || action === 'split') && values.suggestion_id !== undefined) {
    suggestion = idFrom(values.suggestion_id) ?? undefined;
    if (!suggestion) return see(withCode(back, 'invalid_id'));
    json.suggestion_id = suggestion;
  }
  if (action === 'rename') json.name = values.name;
  if (action === 'merge' || action === 'move') {
    const target = destination(values.into);
    if (!target) return see(withCode(back, 'invalid_id'));
    Object.assign(json, target);
  }
  if (action === 'move') {
    const selected = Object.keys(values).filter((key) => key.startsWith('segment-'));
    if (!selected.length || selected.some((key) => values[key] !== 'yes')) {
      const query = new URLSearchParams({ error: 'move_selection', version: String(version) });
      if (idFrom(values.per_page)) query.set('per_page', String(values.per_page));
      for (const field of ['cursor', 'active', 'proposed']) {
        const cursor = values[field];
        if (typeof cursor === 'string' && /^[a-zA-Z0-9_-]{1,1024}$/.test(cursor)) query.set(field, cursor);
      }
      return see(`${back}?${query}`);
    }
    const segments = selected.map((key) => idFrom(key.slice(8)));
    if (segments.includes(null)) return see(withCode(back, 'invalid_id'));
    json.segments = segments;
  }
  if (action === 'split') {
    const count = groupCount(values.groups);
    if (!count) return see(withCode(back, 'invalid_groups'));
    const offered = await preview(caller, id, count, suggestion);
    if (offered.kind === 'unauthorised') return signedOut();
    if (offered.kind === 'rate_limited') return see(withCode(back, 'rate', offered.retryAfter));
    if (offered.kind === 'error') return see(withCode(back, offered.code));
    const groups = selectedGroups(offered.value, version, values);
    if (groups === 'invalid_groups') {
      const query = new URLSearchParams({ version: String(version), groups: String(count), error: 'split_selection' });
      if (json.suggestion_id) query.set('suggestion_id', String(json.suggestion_id));
      return see(`${back}/split?${query}`);
    }
    if (typeof groups === 'string') return see(withCode(back, groups));
    json.groups = groups;
  }

  const result = await callApi('POST', `/workspaces/${caller.workspaceId}${path}/${action}`, {
    ...caller, json, rename: action === 'rename',
  });
  if (result.kind === 'ok') {
    if (action === 'accept') return see('/themes?notice=accept');
    const query = new URLSearchParams({ notice: action });
    if (action === 'move' && idFrom(values.per_page)) query.set('per_page', String(values.per_page));
    if (action === 'move' && typeof values.cursor === 'string' && /^[a-zA-Z0-9_-]{1,1024}$/.test(values.cursor)) {
      query.set('cursor', values.cursor);
    }
    return see(`${path}?${query}${action === 'move' ? '#segments' : ''}`);
  }
  const refused = refusal(result, back);
  if (refused) return refused;
  return see(withCode(back, result.kind === 'rejected' ? editProblem(result) : 'unreachable'));
}
