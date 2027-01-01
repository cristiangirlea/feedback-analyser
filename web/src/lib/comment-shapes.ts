import { moment } from './import-shapes.ts';
import type { Span } from './masked.ts';
import { positiveInteger, record } from './shape.ts';

// A comment as this site shows it: masked text, the places and labels of its masked parts, and
// what it is filed under. Rebuilt from named fields of the API's answer; nothing else is kept.
export type Comment = {
  id: number;
  sourceId: number;
  importId: number | null;
  maskedText: string;
  spans: Span[];
  ranges?: { start: number; end: number }[];
  commentedAt: string | null;
  rating: number | null;
  language: string | null;
  labels: [string, string][];
};

export type CommentPage = {
  comments: Comment[];
  total: number;
  // What the API applied: the page's form and links, the next page's included, are written from it.
  applied: AppliedQuery;
  // Set for a search: whether the package's limit cut the matches short.
  limited: boolean;
  outcome: string | null;
};

function offset(value: unknown): number | null {
  return typeof value === 'number' && Number.isSafeInteger(value) && value >= 0 ? value : null;
}

export function publicSpans(value: unknown): Span[] | null {
  if (!Array.isArray(value)) return null;
  const spans: Span[] = [];
  for (const item of value) {
    const raw = record(item);
    const start = offset(raw?.start);
    const end = offset(raw?.end);
    if (!raw || start === null || end === null || typeof raw.label !== 'string') return null;
    spans.push({ start, end, label: raw.label });
  }
  return spans;
}

function parseRanges(value: unknown, length: number) {
  if (!Array.isArray(value)) return null;
  const ranges = [];
  for (const item of value) {
    const raw = record(item);
    const start = offset(raw?.start);
    const end = offset(raw?.end);
    if (start === null || end === null || start >= end || end > length) return null;
    ranges.push({ start, end });
  }
  return ranges;
}

function publicLabels(value: unknown): [string, string][] | null {
  // PHP writes an empty object as one; a list is accepted only when empty.
  if (Array.isArray(value)) return value.length === 0 ? [] : null;
  const raw = record(value);
  if (!raw) return null;
  return Object.entries(raw)
    .filter((entry): entry is [string, string] => typeof entry[1] === 'string')
    .sort(([a], [b]) => (a < b ? -1 : a > b ? 1 : 0));
}

export function publicComment(value: unknown): Comment | null {
  const raw = record(value);
  const id = positiveInteger(raw?.id);
  const sourceId = positiveInteger(raw?.source_id);
  const spans = publicSpans(raw?.spans);
  const labels = publicLabels(raw?.labels);
  if (!raw || id === null || sourceId === null || typeof raw.masked_text !== 'string' || spans === null || labels === null) return null;
  const ranges = raw.theme_ranges === undefined ? undefined : parseRanges(raw.theme_ranges, Array.from(raw.masked_text).length);
  if (ranges === null) return null;
  return {
    ...(ranges ? { ranges } : {}),
    id,
    sourceId,
    importId: positiveInteger(raw.import_id),
    maskedText: raw.masked_text,
    spans,
    commentedAt: moment(raw.commented_at),
    rating: typeof raw.rating === 'number' && Number.isSafeInteger(raw.rating) ? raw.rating : null,
    language: typeof raw.language === 'string' && raw.language !== '' ? raw.language : null,
    labels,
  };
}

// The filter of the comment list as the API applied it, which the page's form and links are written from.
export type CommentFilter = {
  source: number | null;
  import: number | null;
  from: string | null;
  to: string | null;
  rating: number | null;
  language: string | null;
  labels: [string, string][];
  q: string | null;
  question?: number;
  part?: 'cited' | 'read';
  theme?: number | 'none' | null;
  themeSentiment?: 'negative' | 'mixed' | null;
};

export const NO_FILTER: CommentFilter = { source: null, import: null, from: null, to: null, rating: null, language: null, labels: [], q: null };

// The query the API says it applied to a page: its filter, whether a search ordered it, and the next page's cursor.
export type AppliedQuery = { filter: CommentFilter; searched: boolean; cursor: string | null };

function idOrNull(value: unknown): number | null | undefined {
  return value === null ? null : (positiveInteger(value) ?? undefined);
}

function textOrNull(value: unknown): string | null | undefined {
  return value === null ? null : typeof value === 'string' && value !== '' ? value : undefined;
}

// Read from the API's `meta.query`; anything not as the API writes it makes the whole of it unreadable.
export function appliedQuery(value: unknown): AppliedQuery | null {
  const raw = record(value);
  if (!raw || !Array.isArray(raw.label) || (raw.sort !== 'id' && raw.sort !== 'best_match' && raw.sort !== 'mentions')) return null;
  const labels: [string, string][] = [];
  for (const item of raw.label) {
    const pair = record(item);
    if (!pair || typeof pair.name !== 'string' || typeof pair.value !== 'string') return null;
    labels.push([pair.name, pair.value]);
  }
  const rating = raw.rating === null ? null : typeof raw.rating === 'number' && Number.isSafeInteger(raw.rating) ? raw.rating : undefined;
  const theme = raw.theme === 'none' ? 'none' : idOrNull(raw.theme ?? null);
  const sentiment = raw.theme_sentiment ?? null;
  if (theme === undefined || (sentiment !== null && (theme === null || (sentiment !== 'negative' && sentiment !== 'mixed')))) return null;
  const question = positiveInteger(raw.question);
  const part = raw.part;
  if ((raw.question !== undefined || part !== undefined) && (!question || (part !== 'cited' && part !== 'read'))) return null;
  if ((theme || question) && (raw.q !== null || raw.sort !== 'id')) return null;
  const filter = {
    ...(question ? { question, part } : {}),
    ...(theme ? { theme, themeSentiment: sentiment } : {}),
    q: textOrNull(raw.q),
    source: idOrNull(raw.source),
    import: idOrNull(raw.import),
    from: textOrNull(raw.from),
    to: textOrNull(raw.to),
    rating,
    language: textOrNull(raw.language),
    labels,
  };
  if (Object.values(filter).some((part) => part === undefined)) return null;
  const cursor = textOrNull(raw.cursor);
  if (cursor === undefined) return null;
  return { filter: filter as CommentFilter, searched: raw.sort === 'best_match', cursor };
}

// The same filter written out: for the page's links and for the call to the API.
export function filterQuery(filter: CommentFilter, cursor: string | null = null): URLSearchParams {
  const query = new URLSearchParams();
  if (filter.question && filter.part) {
    query.set('question', String(filter.question));
    query.set('part', filter.part);
  }
  if (filter.theme) query.set('theme', String(filter.theme));
  if (filter.themeSentiment) query.set('theme_sentiment', filter.themeSentiment);
  if (filter.q) query.set('q', filter.q);
  if (filter.source !== null) query.set('source', String(filter.source));
  if (filter.import !== null) query.set('import', String(filter.import));
  if (filter.from) query.set('from', filter.from);
  if (filter.to) query.set('to', filter.to);
  if (filter.rating !== null) query.set('rating', String(filter.rating));
  if (filter.language) query.set('language', filter.language);
  filter.labels.forEach(([column, value], n) => {
    query.set(`label[${n}][name]`, column);
    query.set(`label[${n}][value]`, value);
  });
  if (cursor) query.set('cursor', cursor);
  return query;
}

// The address of a list: the workspace first, so a copied link never shows another workspace's rows.
export function commentsAddress(workspaceId: number, filter: CommentFilter, cursor: string | null = null): string {
  const query = filterQuery(filter, cursor).toString();
  return `/comments?workspace=${workspaceId}${query === '' ? '' : `&${query}`}`;
}

export function isFiltered(filter: CommentFilter): boolean {
  return filterQuery(filter).toString() !== '';
}
