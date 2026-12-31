import { publicSpans } from './comment-shapes.ts';
import type { Span } from './masked.ts';
import { listOf } from './import-shapes.ts';
import { positiveInteger, record } from './shape.ts';

export const STATUSES = ['active', 'proposed', 'archived', 'merged'] as const;
export type Status = (typeof STATUSES)[number];
export type Theme = {
  id: number;
  name: string;
  description: string | null;
  keywords: string[];
  status: Status;
  namedBy: 'model' | 'person';
  version: number;
  count: number;
  mergedInto: number | null;
};
export type Segment = { id: number; commentId: number; text: string; spans: Span[] };
export type Target = Pick<Theme, 'id' | 'name' | 'count' | 'status' | 'version'>;
export type Suggestion = { id: number; kind: 'merge'; other: Target } | { id: number; kind: 'split' };
export type Detail = Theme & { exemplars: Segment[]; suggestions: Suggestion[] };
export type Group = { ids: number[]; count: number; examples: Segment[] };
export type Preview = { version: number; partCount: number; groups: Group[]; members?: Listing<Segment> };
export type Listing<T> = { rows: T[]; total: number; next: string | null };

export function displayText(text: string): string {
  return text.replace(/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/gu, ' ');
}

export function count(value: unknown): number | null {
  return typeof value === 'number' && Number.isSafeInteger(value) && value >= 0 ? value : null;
}

export function publicTheme(value: unknown): Theme | null {
  const raw = record(value);
  const id = positiveInteger(raw?.id);
  const version = positiveInteger(raw?.version);
  const members = count(raw?.member_count);
  const status = STATUSES.find((s) => s === raw?.status);
  const mergedInto = positiveInteger(raw?.merged_into_id);
  const keywords = listOf(raw?.keywords, (item) => {
    const term = record(item)?.term;
    return typeof term === 'string' ? displayText(term) : null;
  });
  if (!raw || !id || !version || members === null || !status || !keywords || typeof raw.name !== 'string') return null;
  if (raw.description !== null && typeof raw.description !== 'string') return null;
  if (raw.named_by !== 'model' && raw.named_by !== 'person') return null;
  if (raw.merged_into_id !== null && (!mergedInto || mergedInto === id || status !== 'merged')) return null;
  return {
    id, version, status, mergedInto, keywords, count: members, namedBy: raw.named_by,
    name: displayText(raw.name),
    description: raw.description === null ? null : displayText(raw.description),
  };
}

export function publicSegment(value: unknown): Segment | null {
  const raw = record(value);
  const id = positiveInteger(raw?.id);
  const commentId = positiveInteger(raw?.comment_id);
  const spans = publicSpans(raw?.spans);
  if (!id || !commentId || !spans || typeof raw?.masked_text !== 'string') return null;
  const text = displayText(raw.masked_text);
  const length = Array.from(text).length;
  if (spans.some(({ start, end }) => start >= end || end > length)) return null;
  return { id, commentId, text, spans };
}

function suggestion(value: unknown, theme: number): Suggestion | null {
  const raw = record(value);
  const id = positiveInteger(raw?.id);
  if (!raw || !id) return null;
  if (raw.kind === 'split') return { id, kind: 'split' };
  const target = record(raw.other);
  const other = positiveInteger(target?.id);
  const version = positiveInteger(target?.version);
  const members = count(target?.member_count);
  const status = target?.status;
  if (raw.kind !== 'merge' || !other || other === theme || !version || members === null ||
      (status !== 'active' && status !== 'proposed') || typeof target?.name !== 'string') return null;
  return { id, kind: 'merge', other: { id: other, version, status, count: members, name: displayText(target.name) } };
}

export function publicDetail(value: unknown): Detail | null {
  const theme = publicTheme(value);
  const raw = record(value);
  if (!theme || !raw) return null;
  const exemplars = listOf(raw.exemplars, publicSegment);
  const suggestions = listOf(raw.suggestions, (item) => suggestion(item, theme.id));
  return exemplars && suggestions ? { ...theme, exemplars, suggestions } : null;
}

function group(value: unknown): Group | null {
  const raw = record(value);
  const ids = listOf(raw?.ids, positiveInteger);
  const examples = listOf(raw?.examples, publicSegment);
  if (!ids?.length || raw?.count !== ids.length || !examples || examples.length !== Math.min(3, ids.length) ||
      examples.some((item, index) => item.id !== ids[index])) return null;
  return { ids, count: ids.length, examples };
}

export function publicPreview(value: unknown): Preview | null {
  const raw = record(value);
  const version = positiveInteger(raw?.version);
  const groups = listOf(raw?.groups, group);
  const partCount = count(raw?.part_count);
  if (!version || !groups || partCount === null || groups.length !== Math.min(partCount, 5)) return null;
  const ids = groups.flatMap((item) => item.ids);
  if (new Set(ids).size !== ids.length) return null;
  if (raw?.members === undefined) return { version, partCount, groups };
  const members = listing(raw.members, publicSegment);
  return members ? { version, partCount, groups, members } : null;
}

export function listing<T>(value: unknown, rebuild: (item: unknown) => T | null): Listing<T> | null {
  const body = record(value);
  const meta = record(body?.meta);
  const rows = listOf(body?.data, rebuild);
  const total = count(meta?.total);
  const next = meta?.next_cursor;
  if (!rows || total === null || total < rows.length || (next !== null && (typeof next !== 'string' || !next))) return null;
  return { rows, total, next };
}
