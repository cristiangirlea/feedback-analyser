import { callApi } from './api.ts';
import type { Failure } from './failure.ts';
import {
  listOf,
  publicImport,
  publicPreview,
  publicRow,
  publicSource,
  type Import,
  type Preview,
  type Row,
  type Shown,
  type Source,
} from './import-shapes.ts';
import { record } from './shape.ts';

// Why something asked of the API for a page is not there to show.
export type Missing = { kind: 'missing' } | { kind: 'forbidden' } | { kind: 'gone' };
export type Read<T> = { kind: 'ok'; value: T } | Failure | Missing;

// For an address whose id is not one: the same answer as for an id the API does not know.
export const NO_SUCH: Read<never> = { kind: 'missing' };

export type Caller = { token: string; address: string | undefined; workspaceId: number };

// The most pages of a list one request follows; beyond it the page says there are more.
export const LIST_PAGES = 20;

export async function get(caller: Caller, path: string): Promise<Read<Record<string, unknown>>> {
  const result = await callApi('GET', `/workspaces/${caller.workspaceId}${path}`, { token: caller.token, address: caller.address });
  if (result.kind === 'ok') return { kind: 'ok', value: result.body };
  if (result.kind === 'unauthorised') return { kind: 'expired' };
  if (result.kind === 'rate_limited') return result;
  if (result.kind === 'rejected' && result.status === 404) return { kind: 'missing' };
  if (result.kind === 'rejected' && result.status === 403) return { kind: 'forbidden' };
  if (result.kind === 'rejected' && result.status === 409) return { kind: 'gone' };
  return { kind: 'unreachable' };
}

export async function one<T>(caller: Caller, path: string, rebuild: (value: unknown) => T | null): Promise<Read<T>> {
  const answer = await get(caller, path);
  if (answer.kind !== 'ok') return answer;
  const value = rebuild(answer.value.data);
  return value === null ? { kind: 'unreachable' } : { kind: 'ok', value };
}

// A whole list through the API's cursor, at the API's own page size.
async function all<T>(caller: Caller, path: string, rebuild: (value: unknown) => T | null): Promise<Read<{ items: T[]; more: boolean }>> {
  const items: T[] = [];
  let cursor: string | null = null;
  for (let page = 0; page < LIST_PAGES; page += 1) {
    const answer = await get(caller, cursor ? `${path}?cursor=${encodeURIComponent(cursor)}` : path);
    if (answer.kind !== 'ok') return answer;
    const rows = listOf(answer.value.data, rebuild);
    if (!rows) return { kind: 'unreachable' };
    items.push(...rows);
    const next = record(answer.value.meta)?.next_cursor;
    cursor = typeof next === 'string' && next !== '' ? next : null;
    if (!cursor) return { kind: 'ok', value: { items, more: false } };
  }
  return { kind: 'ok', value: { items, more: true } };
}

export const listSources = (caller: Caller) => all<Source>(caller, '/sources', publicSource);

export async function sourcePage(caller: Caller, cursor?: string): Promise<Read<{ items: Source[]; next: string | null }>> {
  const answer = await get(caller, cursor ? `/sources?cursor=${encodeURIComponent(cursor)}` : '/sources');
  if (answer.kind !== 'ok') return answer;
  const items = listOf(answer.value.data, publicSource);
  const next = record(answer.value.meta)?.next_cursor;
  if (!items || (next !== null && (typeof next !== 'string' || !next))) return { kind: 'unreachable' };
  return { kind: 'ok', value: { items, next } };
}
export const readSource = (caller: Caller, id: number) => one<Source>(caller, `/sources/${id}`, publicSource);
export const listImports = (caller: Caller, sourceId: number) => all<Import>(caller, `/sources/${sourceId}/imports`, publicImport);
export const readImport = (caller: Caller, id: number) => one<Import>(caller, `/imports/${id}`, publicImport);
export const readPreview = (caller: Caller, id: number) => one<Preview>(caller, `/imports/${id}/preview`, publicPreview);

export type RowPage = { rows: Row[]; total: number; next: string | null };

// One page of the rows behind a count; the total comes from the API with the list, from the same filter.
export async function readRows(caller: Caller, importId: number, filter: { show: Shown; reason: string | null; cursor: string | null }): Promise<Read<RowPage>> {
  const query = new URLSearchParams({ show: filter.show });
  if (filter.reason) query.set('reason', filter.reason);
  if (filter.cursor) query.set('cursor', filter.cursor);

  const answer = await get(caller, `/imports/${importId}/rows?${query.toString()}`);
  if (answer.kind !== 'ok') return answer;
  const rows = listOf(answer.value.data, publicRow);
  const meta = record(answer.value.meta);
  const total = meta?.total;
  if (!rows || typeof total !== 'number' || !Number.isSafeInteger(total) || total < 0) return { kind: 'unreachable' };
  const next = typeof meta?.next_cursor === 'string' && meta.next_cursor !== '' ? meta.next_cursor : null;
  return { kind: 'ok', value: { rows, total, next } };
}
