import { cache } from 'react';
import { callApi } from './api';
import { get, one, type Caller, type Read } from './imports';
import { editProblem } from './theme-edits';
import { record } from './shape';
import { STATUSES, listing, publicDetail, publicPreview, publicSegment, publicTheme, type Listing, type Status, type Theme } from './theme-shapes';

export const readTheme = cache((caller: Caller, id: number) => one(caller, `/themes/${id}`, publicDetail));

async function pageOf<T>(caller: Caller, path: string, rebuild: (value: unknown) => T | null): Promise<Read<Listing<T>>> {
  const result = await get(caller, path);
  if (result.kind !== 'ok') return result;
  const list = listing(result.value, rebuild);
  return list ? { kind: 'ok', value: list } : { kind: 'unreachable' };
}

export async function themeList(caller: Caller, cursors: Partial<Record<Status, string | undefined>>) {
  const query = new URLSearchParams({ board: '1' });
  for (const status of STATUSES) {
    const cursor = cursors[status];
    if (cursor) query.set(status, cursor);
  }
  const result = await get(caller, `/themes?${query}`);
  const pages = result.kind === 'ok' ? record(result.value.data) : null;
  return STATUSES.map((status) => {
    const value = listing(pages?.[status], publicTheme);
    const list: Read<Listing<Theme>> = result.kind !== 'ok' ? result : value ? { kind: 'ok', value } : { kind: 'unreachable' };
    return { status, list };
  });
}

export const listThemes = cache((caller: Caller, status: Status, cursor?: string) => {
  const query = new URLSearchParams({ status });
  if (cursor) query.set('cursor', cursor);
  return pageOf(caller, `/themes?${query}`, publicTheme);
});

export function listSegments(caller: Caller, id: number, cursor?: string, size?: number) {
  const query = new URLSearchParams();
  if (cursor) query.set('cursor', cursor);
  if (size) query.set('per_page', String(size));
  return pageOf(caller, `/themes/${id}/segments?${query}`, publicSegment);
}

export async function targets(caller: Caller, source: number, cursor?: string, proposed?: string) {
  const choices: Theme[] = [];
  const next: { status: Status; cursor: string }[] = [];
  for (const status of ['active', 'proposed'] as const) {
    const result = await listThemes(caller, status, status === 'active' ? cursor : proposed);
    if (result.kind !== 'ok') return result;
    choices.push(...result.value.rows.filter((row) => row.id !== source));
    if (result.value.next) next.push({ status, cursor: result.value.next });
  }
  return { kind: 'ok' as const, value: choices, next };
}

export async function preview(caller: Caller, id: number, count: number, suggestion?: number, group?: number, cursor?: string) {
  const query = new URLSearchParams({ groups: String(count) });
  if (suggestion) query.set('suggestion_id', String(suggestion));
  if (group) query.set('group', String(group));
  if (cursor) query.set('cursor', cursor);
  const result = await callApi('GET', `/workspaces/${caller.workspaceId}/themes/${id}/split?${query}`, caller);
  if (result.kind === 'ok') {
    const value = publicPreview(result.body.data);
    if (value) return { kind: 'ok' as const, value };
  }
  if (result.kind === 'rejected') return { kind: 'error' as const, code: editProblem(result) };
  if (result.kind === 'unauthorised' || result.kind === 'rate_limited') return result;
  return { kind: 'error' as const, code: 'unreachable' };
}
