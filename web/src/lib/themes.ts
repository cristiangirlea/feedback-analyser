import { cache } from 'react';
import { callApi } from './api';
import { readComment } from './comments';
import { get, LIST_PAGES, one, type Caller, type Read } from './imports';
import { editProblem } from './theme-edits';
import { excerpt, listing, publicDetail, publicPreview, publicSegment, publicTheme, type Listing, type Segment, type Status, type Theme } from './theme-shapes';

export const readTheme = cache((caller: Caller, id: number) => one(caller, `/themes/${id}`, publicDetail));

async function pageOf<T>(caller: Caller, path: string, rebuild: (value: unknown) => T | null): Promise<Read<Listing<T>>> {
  const result = await get(caller, path);
  if (result.kind !== 'ok') return result;
  const list = listing(result.value, rebuild);
  return list ? { kind: 'ok', value: list } : { kind: 'unreachable' };
}

export const listThemes = cache((caller: Caller, status: Status, cursor?: string) => {
  const query = new URLSearchParams({ status });
  if (cursor) query.set('cursor', cursor);
  return pageOf(caller, `/themes?${query}`, publicTheme);
});

export function listSegments(caller: Caller, id: number, cursor?: string) {
  const query = cursor ? `?cursor=${encodeURIComponent(cursor)}` : '';
  return pageOf(caller, `/themes/${id}/segments${query}`, publicSegment);
}

export async function targets(caller: Caller, source: number, cursor?: string, proposed?: string) {
  const choices: Theme[] = [];
  const next: { status: Status; cursor: string }[] = [];
  for (const status of ['active', 'proposed'] as const) {
    let point = status === 'active' ? cursor : proposed;
    for (let page = 0; page < 2; page++) {
      const result = await listThemes(caller, status, point);
      if (result.kind !== 'ok') return result;
      choices.push(...result.value.rows.filter((row) => row.id !== source));
      point = result.value.next ?? undefined;
      if (!point) break;
    }
    if (point) next.push({ status, cursor: point });
  }
  return { kind: 'ok' as const, value: choices, next };
}

export async function preview(caller: Caller, id: number, count: number) {
  const result = await callApi('GET', `/workspaces/${caller.workspaceId}/themes/${id}/split?groups=${count}`, caller);
  if (result.kind === 'ok') {
    const value = publicPreview(result.body.data);
    if (value) return { kind: 'ok' as const, value };
  }
  if (result.kind === 'rejected') return { kind: 'error' as const, code: editProblem(result) };
  if (result.kind === 'unauthorised' || result.kind === 'rate_limited') return result;
  return { kind: 'error' as const, code: 'unreachable' };
}

// The split gives ids only, so follow the members until the requested examples have been read.
export async function examples(caller: Caller, id: number, ids: number[]) {
  const wanted = new Set(ids);
  const rows = new Map<number, Segment>();
  let cursor: string | undefined;
  for (let page = 0; page < LIST_PAGES && wanted.size; page++) {
    const result = await listSegments(caller, id, cursor);
    if (result.kind !== 'ok') return result;
    for (const item of result.value.rows) {
      if (wanted.delete(item.id)) rows.set(item.id, item);
    }
    cursor = result.value.next ?? undefined;
    if (!cursor) break;
  }
  if (wanted.size && !cursor) return { kind: 'missing' as const };
  return { kind: 'ok' as const, value: rows };
}

const commentOf = cache(readComment);

export async function excerpts(caller: Caller, segments: Segment[]) {
  const shown = new Map<number, ReturnType<typeof excerpt>>();
  for (const segment of segments) {
    const comment = await commentOf(caller, segment.commentId);
    if (comment.kind !== 'ok') return comment;
    shown.set(segment.id, excerpt(segment, comment.value));
  }
  return { kind: 'ok' as const, value: shown };
}
