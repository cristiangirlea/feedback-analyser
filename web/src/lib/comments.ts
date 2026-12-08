import { callApi } from './api';
import { listOf } from './import-shapes';
import { one, type Caller, type Read } from './imports';
import { filterQuery, publicComment, type Comment, type CommentFilter, type CommentPage } from './comment-shapes';
import { record } from './shape';

// The fields of the filter the API may name when it cannot read one; any other name is not shown.
export const FILTER_FIELDS = ['q', 'source', 'import', 'from', 'to', 'rating', 'language', 'label', 'cursor', 'per_page'] as const;
export type FilterField = (typeof FILTER_FIELDS)[number];

export type ListRead = Read<CommentPage> | { kind: 'invalid'; field: FilterField | null };

// One page of the comments of a filter; the total comes from the API with the list, from the same filter.
export async function readComments(caller: Caller, filter: CommentFilter, cursor: string | null, perPage: number | null = null): Promise<ListRead> {
  const params = filterQuery(filter, cursor);
  if (perPage !== null) params.set('per_page', String(perPage));
  const query = params.toString();
  const path = `/workspaces/${caller.workspaceId}/comments${query === '' ? '' : `?${query}`}`;
  const result = await callApi('GET', path, { token: caller.token, address: caller.address });

  if (result.kind === 'unauthorised') return { kind: 'expired' };
  if (result.kind === 'rate_limited' || result.kind === 'unreachable') return result;
  if (result.kind === 'rejected') {
    if (result.status === 404) return { kind: 'missing' };
    if (result.status === 403) return { kind: 'forbidden' };
    if (result.status === 422) {
      const named = Object.keys(record(result.body.errors) ?? {});
      return { kind: 'invalid', field: FILTER_FIELDS.find((field) => named.includes(field)) ?? null };
    }
    return { kind: 'unreachable' };
  }

  const comments = listOf(result.body.data, publicComment);
  const meta = record(result.body.meta);
  const total = meta?.total;
  if (!comments || typeof total !== 'number' || !Number.isSafeInteger(total) || total < 0) return { kind: 'unreachable' };
  const next = typeof meta?.next_cursor === 'string' && meta.next_cursor !== '' ? meta.next_cursor : null;
  const search = record(meta?.search);
  return {
    kind: 'ok',
    value: {
      comments,
      total,
      next,
      limited: search?.limited === true,
      outcome: typeof search?.outcome === 'string' ? search.outcome : null,
    },
  };
}

export const readComment = (caller: Caller, id: number) => one<Comment>(caller, `/comments/${id}`, publicComment);
