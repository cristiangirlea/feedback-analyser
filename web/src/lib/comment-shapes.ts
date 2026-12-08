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
  commentedAt: string | null;
  rating: number | null;
  language: string | null;
  labels: [string, string][];
};

export type CommentPage = {
  comments: Comment[];
  total: number;
  next: string | null;
  // Set for a search: whether the package's limit cut the matches short.
  limited: boolean;
  outcome: string | null;
};

function offset(value: unknown): number | null {
  return typeof value === 'number' && Number.isSafeInteger(value) && value >= 0 ? value : null;
}

function publicSpans(value: unknown): Span[] | null {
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
  return {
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

// The filter of the comment list. It is the page's address and the API's query string alike.
export type CommentFilter = {
  source: number | null;
  import: number | null;
  from: string | null;
  to: string | null;
  rating: number | null;
  language: string | null;
  labels: [string, string][];
  q: string | null;
};

export const NO_FILTER: CommentFilter = { source: null, import: null, from: null, to: null, rating: null, language: null, labels: [], q: null };
export const MAX_LABEL_FILTERS = 5;

const DAY = /^[0-9]{4}-[0-9]{2}-[0-9]{2}$/;
const ID = /^[1-9][0-9]{0,17}$/;

function one(value: string | string[] | undefined): string | null {
  const given = Array.isArray(value) ? value[0] : value;
  return given === undefined || given.trim() === '' ? null : given.trim();
}

function idOf(value: string | null): number | null {
  return value !== null && ID.test(value) && Number.isSafeInteger(Number(value)) ? Number(value) : null;
}

// Reads the filter from a page address. What cannot be read is left out, and the API has the last word.
export function filterFromAddress(query: Record<string, string | string[] | undefined>): CommentFilter {
  const from = one(query.from);
  const to = one(query.to);
  const rating = one(query.rating);
  const labels: [string, string][] = [];
  for (const [key, value] of Object.entries(query)) {
    const match = /^label\[(.{1,64})\]$/u.exec(key);
    const given = one(value);
    if (match && given !== null && labels.length < MAX_LABEL_FILTERS) labels.push([match[1], given]);
  }
  return {
    source: idOf(one(query.source)),
    import: idOf(one(query.import)),
    from: from !== null && DAY.test(from) ? from : null,
    to: to !== null && DAY.test(to) ? to : null,
    rating: rating !== null && /^-?[0-9]{1,5}$/.test(rating) ? Number(rating) : null,
    language: one(query.language),
    labels,
    q: one(query.q),
  };
}

// The first part of the address that names a filter the page cannot read, so the page can say so
// instead of showing an unfiltered list under it; null when every part was read.
export function unreadableField(query: Record<string, string | string[] | undefined>): 'source' | 'import' | 'from' | 'to' | 'rating' | 'label' | null {
  const filter = filterFromAddress(query);
  for (const field of ['source', 'import', 'from', 'to', 'rating'] as const) {
    if (one(query[field]) !== null && filter[field] === null) return field;
  }
  const labels = Object.keys(query).filter((key) => key === 'label' || key.startsWith('label['));
  if (labels.length !== filter.labels.length) return 'label';
  return null;
}

// The same filter written out: for the page's links and for the call to the API.
export function filterQuery(filter: CommentFilter, cursor: string | null = null): URLSearchParams {
  const query = new URLSearchParams();
  if (filter.q) query.set('q', filter.q);
  if (filter.source !== null) query.set('source', String(filter.source));
  if (filter.import !== null) query.set('import', String(filter.import));
  if (filter.from) query.set('from', filter.from);
  if (filter.to) query.set('to', filter.to);
  if (filter.rating !== null) query.set('rating', String(filter.rating));
  if (filter.language) query.set('language', filter.language);
  for (const [column, value] of filter.labels) query.set(`label[${column}]`, value);
  if (cursor) query.set('cursor', cursor);
  return query;
}

export function commentsAddress(filter: CommentFilter, cursor: string | null = null): string {
  const query = filterQuery(filter, cursor).toString();
  return query === '' ? '/comments' : `/comments?${query}`;
}

export function isFiltered(filter: CommentFilter): boolean {
  return filterQuery(filter).toString() !== '';
}
