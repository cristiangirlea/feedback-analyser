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
// One part of a label filter: label[n][name] or label[n][value]. The column is a value, so any name travels.
// The index is written as PHP keys a list, so no two spellings of one index can name two pairs.
const LABEL_PART = /^label\[(0|[1-9][0-9]?)\]\[(name|value)\]$/;

type Query = Record<string, string | string[] | undefined>;

function one(value: string | string[] | undefined): string | null {
  const given = Array.isArray(value) ? value[0] : value;
  return given === undefined || given.trim() === '' ? null : given.trim();
}

function idOf(value: string | null): number | null {
  return value !== null && ID.test(value) && Number.isSafeInteger(Number(value)) ? Number(value) : null;
}

// The label filters of an address in their order, and whether every label part of it was read.
// A name and a value are kept exactly as sent, as the API validates them; a part given twice is not read.
function labelsOf(query: Query): { labels: [string, string][]; complete: boolean } {
  const pairs = new Map<string, { name?: string; value?: string }>();
  let complete = true;
  for (const [key, value] of Object.entries(query)) {
    if (key !== 'label' && !key.startsWith('label[')) continue;
    const match = LABEL_PART.exec(key);
    if (!match || typeof value !== 'string' || value === '') {
      complete = false;
      continue;
    }
    const pair = pairs.get(match[1]) ?? {};
    pair[match[2] as 'name' | 'value'] = value;
    pairs.set(match[1], pair);
  }
  const labels: [string, string][] = [];
  for (const n of [...pairs.keys()].sort((a, b) => Number(a) - Number(b))) {
    const { name, value } = pairs.get(n) ?? {};
    const usable = name !== undefined && value !== undefined && !labels.some(([column]) => column === name);
    if (usable && labels.length < MAX_LABEL_FILTERS) labels.push([name, value]);
    else complete = false;
  }
  return { labels, complete };
}

// Reads the filter from a page address. What cannot be read is left out, and the API has the last word.
export function filterFromAddress(query: Query): CommentFilter {
  const from = one(query.from);
  const to = one(query.to);
  const rating = one(query.rating);
  return {
    source: idOf(one(query.source)),
    import: idOf(one(query.import)),
    from: from !== null && DAY.test(from) ? from : null,
    to: to !== null && DAY.test(to) ? to : null,
    rating: rating !== null && /^-?[0-9]{1,5}$/.test(rating) ? Number(rating) : null,
    language: one(query.language),
    labels: labelsOf(query).labels,
    q: one(query.q),
  };
}

// The workspace a list address names: its list is shown only in that workspace.
export function workspaceFromAddress(query: Query): number | null {
  return idOf(one(query.workspace));
}

// The first part of the address that names a filter the page cannot read, so the page can say so
// instead of showing an unfiltered list under it; null when every part was read.
export function unreadableField(query: Query): 'workspace' | 'source' | 'import' | 'from' | 'to' | 'rating' | 'label' | null {
  if (one(query.workspace) !== null && workspaceFromAddress(query) === null) return 'workspace';
  const filter = filterFromAddress(query);
  for (const field of ['source', 'import', 'from', 'to', 'rating'] as const) {
    if (one(query[field]) !== null && filter[field] === null) return field;
  }
  if (!labelsOf(query).complete) return 'label';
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
