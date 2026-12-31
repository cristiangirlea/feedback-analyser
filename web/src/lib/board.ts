import { callApi } from './api.ts';
import { appliedQuery, type CommentFilter } from './comment-shapes.ts';
import { fieldErrors, type FieldError } from './comments.ts';
import { listOf } from './import-shapes.ts';
import type { Caller, Read } from './imports.ts';
import { positiveInteger, record } from './shape.ts';
import { count, displayText } from './theme-shapes.ts';

export type Counts = { mentions: number; negative: number; mixed: number };
export type Row = Counts & {
  id: number;
  name: string;
  status: 'active' | 'proposed';
  ratio: number | 'new' | null;
  week: string | null;
  alert: boolean;
};

export function counts(value: unknown): Counts | null {
  const raw = record(value);
  const mentions = count(raw?.mentions);
  const negative = count(raw?.negative);
  const mixed = count(raw?.mixed);
  if (mentions === null || negative === null || mixed === null || negative + mixed > mentions) return null;
  return { mentions, negative, mixed };
}

function row(value: unknown): Row | null {
  const raw = record(value);
  const id = positiveInteger(raw?.id);
  const figures = counts(value);
  if (!raw || !id || !figures || typeof raw.name !== 'string' || typeof raw.alert !== 'boolean') return null;
  const { status, ratio, week_start: week } = raw;
  if (status !== 'active' && status !== 'proposed') return null;
  if (ratio !== null && ratio !== 'new' && !(typeof ratio === 'number' && Number.isFinite(ratio) && ratio >= 0)) return null;
  if (week !== null && !(typeof week === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(week))) return null;
  if (week === null && (ratio !== null || raw.alert)) return null;
  return { ...figures, id, status, ratio, week, alert: raw.alert, name: displayText(raw.name) };
}

type Board = {
  themes: Row[];
  comments: number;
  unassigned: Counts;
  processing: boolean;
  filter: CommentFilter;
  next: string | null;
};

export async function readBoard(caller: Caller, query: string): Promise<Read<Board> | { kind: 'invalid'; errors: FieldError[] }> {
  const result = await callApi('GET', `/workspaces/${caller.workspaceId}/themes/board?${query}`, caller);
  if (result.kind === 'unauthorised') return { kind: 'expired' };
  if (result.kind === 'rate_limited' || result.kind === 'unreachable') return result;
  if (result.kind === 'rejected') {
    if (result.status === 422) return { kind: 'invalid', errors: fieldErrors(result.body.errors) };
    return { kind: 'unreachable' };
  }
  const data = record(result.body.data);
  const queryMeta = record(record(result.body.meta)?.query);
  const applied = appliedQuery(queryMeta);
  const themes = listOf(data?.themes, row);
  const comments = count(data?.comments);
  const unassigned = counts(data?.unassigned);
  if (queryMeta?.sort !== 'mentions' || !applied || applied.filter.theme || applied.filter.q || !themes || !unassigned || comments === null ||
      typeof data?.processing !== 'boolean' || unassigned.mentions > comments || themes.some((theme) => theme.mentions > comments)) {
    return { kind: 'unreachable' };
  }
  return { kind: 'ok', value: { themes, comments, unassigned, processing: data.processing, filter: applied.filter, next: applied.cursor } };
}

export function trendText(ratio: Row['ratio']): string {
  if (ratio === null) return 'not enough data';
  if (ratio === 'new') return 'new';
  if (ratio >= 0.9 && ratio <= 1.1) return 'flat';
  if (ratio === 0) return 'none that week';
  if (ratio.toFixed(1) === '0.0') return 'down below 0.1x';
  return `${ratio > 1.1 ? 'up' : 'down'} ${ratio.toFixed(1)}x`;
}

export function negativeShare({ mentions, negative }: Counts): string {
  if (!mentions) return '–';
  if (negative === 0) return '0%';
  if (negative === mentions) return '100%';
  const rounded = Math.round(100 * negative / mentions);
  return rounded === 0 ? '<1%' : rounded === 100 ? '>99%' : `${rounded}%`;
}
