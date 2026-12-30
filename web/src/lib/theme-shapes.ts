import type { Comment } from './comment-shapes.ts';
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
export type Segment = { id: number; commentId: number; text: string };
export type Suggestion = { id: number; kind: 'merge'; other: number } | { id: number; kind: 'split'; parts: number[][] };
export type Detail = Theme & { exemplars: Segment[]; suggestions: Suggestion[] };
export type Preview = { version: number; groups: number[][] };
export type Listing<T> = { rows: T[]; total: number; next: string | null };

export function displayText(text: string): string {
  return text.replace(/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/gu, ' ');
}

function count(value: unknown): number | null {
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
  return id && commentId && typeof raw?.masked_text === 'string' ? { id, commentId, text: raw.masked_text } : null;
}

function groups(value: unknown): number[][] | null {
  const parts = listOf(value, (item) => listOf(item, positiveInteger));
  if (!parts || parts.some((part) => !part.length)) return null;
  const ids = parts.flat();
  return new Set(ids).size === ids.length ? parts : null;
}

function suggestion(value: unknown, theme: number): Suggestion | null {
  const raw = record(value);
  const id = positiveInteger(raw?.id);
  const source = positiveInteger(raw?.theme_id);
  const target = positiveInteger(raw?.other_theme_id);
  if (!raw || !id || !source) return null;
  if (raw.kind === 'merge' && target && target !== source && (source === theme || target === theme)) {
    return { id, kind: 'merge', other: source === theme ? target : source };
  }
  if (raw.kind === 'split' && source === theme && raw.other_theme_id === null) {
    const parts = groups(raw.parts);
    if (parts?.length) return { id, kind: 'split', parts };
  }
  return null;
}

export function publicDetail(value: unknown): Detail | null {
  const theme = publicTheme(value);
  const raw = record(value);
  if (!theme || !raw) return null;
  const exemplars = listOf(raw.exemplars, publicSegment);
  const suggestions = listOf(raw.suggestions, (item) => suggestion(item, theme.id));
  return exemplars && suggestions ? { ...theme, exemplars, suggestions } : null;
}

export function publicPreview(value: unknown): Preview | null {
  const raw = record(value);
  const version = positiveInteger(raw?.version);
  const offered = groups(raw?.groups);
  return version && offered && offered.length <= 5 ? { version, groups: offered } : null;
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

// Only a unique cut of the comment has a known offset for its spans.
export function excerpt(segment: Segment, comment: Comment) {
  const at = comment.maskedText.indexOf(segment.text);
  if (segment.commentId !== comment.id || at < 0 || comment.maskedText.indexOf(segment.text, at + 1) >= 0) return null;
  const offset = Array.from(comment.maskedText.slice(0, at)).length;
  return {
    text: displayText(segment.text),
    spans: comment.spans.map(({ start, end, label }) => ({ start: start - offset, end: end - offset, label })),
  };
}
