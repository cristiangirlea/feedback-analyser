import { callApi } from './api.ts';
import { listOf } from './import-shapes.ts';
import { one, type Caller, type Read } from './imports.ts';
import { appliedQuery, publicComment, type Comment, type CommentPage } from './comment-shapes.ts';
import { record } from './shape.ts';

// The API's own words for each part of the query it could not read, in its order: shown as they come.
export type FieldError = { field: string; message: string };

export type ListRead = Read<CommentPage> | { kind: 'invalid'; errors: FieldError[] };

export function fieldErrors(value: unknown): FieldError[] {
  return Object.entries(record(value) ?? {}).flatMap(([field, messages]) => {
    const message = Array.isArray(messages) ? messages.find((item) => typeof item === 'string') : undefined;
    return typeof message === 'string' ? [{ field, message }] : [];
  });
}

/**
 * One page of the comments of a query string, which goes to the API unread: the API alone reads
 * it, and its answer says what it applied. The total comes with the list, from the same filter.
 */
export async function readComments(caller: Caller, query: string): Promise<ListRead> {
  const path = `/workspaces/${caller.workspaceId}/comments${query === '' ? '' : `?${query}`}`;
  const result = await callApi('GET', path, { token: caller.token, address: caller.address });

  if (result.kind === 'unauthorised') return { kind: 'expired' };
  if (result.kind === 'rate_limited' || result.kind === 'unreachable') return result;
  if (result.kind === 'rejected') {
    if (result.status === 404) return { kind: 'missing' };
    if (result.status === 403) return { kind: 'forbidden' };
    if (result.status === 422) return { kind: 'invalid', errors: fieldErrors(result.body.errors) };
    return { kind: 'unreachable' };
  }

  const comments = listOf(result.body.data, publicComment);
  const meta = record(result.body.meta);
  const total = meta?.total;
  const applied = appliedQuery(meta?.query);
  if (record(meta?.query)?.sort === 'mentions') return { kind: 'unreachable' };
  if (!comments || !applied || typeof total !== 'number' || !Number.isSafeInteger(total) || total < 0) return { kind: 'unreachable' };
  if (typeof applied.filter.theme === 'number' && comments.some((comment) => !comment.ranges?.length)) return { kind: 'unreachable' };
  const search = record(meta?.search);
  return {
    kind: 'ok',
    value: {
      comments,
      total,
      applied,
      limited: search?.limited === true,
      outcome: typeof search?.outcome === 'string' ? search.outcome : null,
    },
  };
}

export const readComment = (caller: Caller, id: number) => one<Comment>(caller, `/comments/${id}`, publicComment);
