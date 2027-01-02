import { appliedQuery, filterQuery, type CommentFilter } from './comment-shapes.ts';
import { listOf, MAX_LABELS } from './import-shapes.ts';
import { day, utc } from './investigation-shapes.ts';
import { positiveInteger, record } from './shape.ts';
import { count, listing } from './theme-shapes.ts';

const outcomes = ['answered', 'nothing_found', 'below_threshold', 'no_claims'] as const;
export const modes = {
  keyword: 'Keywords', vector: 'Similar meaning', fused: 'Keywords and similar meaning',
  fused_rerank: 'Keywords and similar meaning, ranked again',
};

function row(value: unknown) {
  const raw = record(value);
  const id = positiveInteger(raw?.id);
  const outcome = outcomes.find((item) => item === raw?.outcome);
  if (!raw || !id || !outcome || typeof raw.masked_question !== 'string' || !raw.masked_question.trim()) return null;
  const { feedback, created_at } = raw;
  if (feedback !== null && feedback !== 'up' && feedback !== 'down') return null;
  if (created_at !== null && !utc(created_at)) return null;
  return { id, masked_question: raw.masked_question, outcome, feedback, created_at };
}

export function questionList(value: unknown) {
  const page = listing(value, row);
  const size = positiveInteger(record(record(value)?.meta)?.per_page);
  if (!page || !size || page.rows.length > size || (page.next && !page.rows.length)) return null;
  if (page.rows.some((item, index) => index && item.id >= page.rows[index - 1].id)) return null;
  return page;
}

function filters(value: unknown): CommentFilter | null {
  const raw = record(value);
  if (!raw || raw.theme === undefined || raw.theme_sentiment === undefined || raw.q !== undefined ||
      raw.question !== undefined || raw.part !== undefined || raw.label === undefined) return null;
  const applied = appliedQuery({ ...raw, label: raw.label ?? [], q: null, sort: 'id', cursor: null });
  if (!applied) return null;
  const { from, to, labels } = applied.filter;
  if ((from !== null && !day(from)) || (to !== null && !day(to)) || (from && to && from > to)) return null;
  if (labels.length > MAX_LABELS || labels.some(([name, value]) => !name || !value) ||
      new Set(labels.map(([name]) => name)).size !== labels.length) return null;
  return applied.filter;
}

function citation(value: unknown) {
  const raw = record(value);
  const number = positiveInteger(raw?.number);
  const comment_id = positiveInteger(raw?.comment_id);
  if (!raw || !number || !comment_id || typeof raw.deleted !== 'boolean') return null;
  const { date, rating, source_name, quote, deleted } = raw;
  if (date !== null && !utc(date)) return null;
  if (rating !== null && (typeof rating !== 'number' || !Number.isSafeInteger(rating))) return null;
  if (source_name !== null && typeof source_name !== 'string') return null;
  if (deleted ? quote !== null || date !== null || rating !== null || source_name !== null
    : typeof quote !== 'string' || !quote.trim() || !source_name) return null;
  return { ...(deleted && raw.note === 'comment deleted' ? { note: 'comment deleted' } : {}), number, comment_id, date, rating, source_name, quote: deleted ? null : String(quote), deleted };
}

function claim(value: unknown) {
  const raw = record(value);
  const citations = listOf(raw?.citations, positiveInteger);
  if (!citations?.length || new Set(citations).size !== citations.length || typeof raw?.text !== 'string' || !raw.text.trim()) return null;
  return { text: raw.text, citations };
}

export type Figure = { count: number; query: string | null };

function figure(value: unknown, expected: URLSearchParams, nullable = false): Figure | null {
  const raw = record(value);
  const total = count(raw?.count);
  if (!raw || total === null) return null;
  if (nullable && raw.query === null && total === 0) return { count: total, query: null };
  if (typeof raw.query !== 'string' || /[?#\s\x5c]/.test(raw.query)) return null;
  // The API can order the same fields differently, but cannot add a workspace or change a filter.
  const given = new URLSearchParams(raw.query);
  given.sort();
  expected.sort();
  return given.toString() === expected.toString() ? { count: total, query: raw.query } : null;
}

export function publicQuestion(value: unknown, expectedId?: number) {
  const item = row(value);
  const raw = record(value);
  const filter = filters(raw?.filters);
  if (!raw || !item || !filter || (expectedId !== undefined && item.id !== expectedId)) return null;
  const { retrieval_mode, confidence, lost_evidence } = raw;
  if (typeof retrieval_mode !== 'string' || !Object.hasOwn(modes, retrieval_mode)) return null;
  if (confidence !== null && confidence !== 'low' && confidence !== 'medium' && confidence !== 'high') return null;
  const claims = listOf(raw.claims, claim);
  const citations = listOf(raw.citations, citation);
  if (!claims || !citations || citations.some((source, i) => source.number !== i + 1)) return null;
  const used = new Set(claims.flatMap((line) => line.citations));
  if (used.size !== citations.length || citations.some((source) => !used.has(source.number))) return null;
  if ((item.outcome === 'answered') !== (claims.length > 0) || (!claims.length && confidence !== null)) return null;
  if (lost_evidence !== (citations.length > 0 && citations.every((source) => source.deleted))) return null;

  const figures = record(raw.figures);
  const query = (part: string) => new URLSearchParams({ question: String(item.id), part });
  const cited = figure(figures?.cited, query('cited'));
  const read = figure(figures?.read, query('read'));
  const in_filters = figure(figures?.in_filters, filterQuery(filter), true);
  if (!cited || !read || !in_filters || (record(raw.filters)?.label === null && in_filters.query !== null)) return null;
  if (cited.count > read.count || (cited.count === 0) !== (!claims.length || lost_evidence)) return null;
  if ((item.outcome === 'nothing_found' || item.outcome === 'below_threshold') && read.count !== 0) return null;
  return {
    ...item, filter, claims, citations, confidence, lost_evidence,
    mode: modes[retrieval_mode as keyof typeof modes], figures: { cited, read, in_filters },
  };
}

export type Question = NonNullable<ReturnType<typeof publicQuestion>>;
