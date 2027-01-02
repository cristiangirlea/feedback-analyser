import { counts, type Counts } from './board.ts';
import { code, listOf, moment } from './import-shapes.ts';
import { positiveInteger, record } from './shape.ts';
import { count, displayText, listing, STATUSES, type Status } from './theme-shapes.ts';

export const STATES = {
  queued: 'Queued', running: 'Running', awaiting_approval: 'Awaiting approval', approved: 'Approved',
  rejected: 'Rejected', not_enough_evidence: 'Not enough evidence', stopped: 'Stopped', failed: 'Failed', cancelled: 'Cancelled',
};
export const KINDS = { reply_template: 'Reply template', internal_ticket: 'Internal ticket', help_article: 'Help article' };
export type RunStatus = keyof typeof STATES;
type Person = { id: number; name: string };
export type Run = {
  id: number; status: RunStatus; reason: string | null;
  theme: { id: number; name: string; status: Status };
  alert_id: number | null; alert_week: string | null; started_by: Person; started_at: string;
  decision: 'approved' | 'rejected' | null; decided_by: Person | null;
};
export type Period = Counts & { from: string; to: string; comments: number; share: number | null };
export type Evidence = { note?: string; comment_id: number; deleted: boolean; quote: string | null; date: string | null; rating: number | null };
export type Draft = {
  revision: number; status: 'pending' | 'approved' | 'rejected' | 'cancelled';
  type: keyof typeof KINDS; changed: string; cause_guess: string; text: string; doubt: boolean;
  figures: Counts & { first: Period; second: Period }; evidence: Evidence[]; lost_evidence: boolean;
  reviewer: Person | null; reviewed_at: string | null;
};

export function day(value: unknown): value is string {
  if (typeof value !== 'string' || !/^\d{4}-\d\d-\d\d$/.test(value)) return false;
  const date = new Date(value);
  return Number.isFinite(date.getTime()) && date.toISOString().slice(0, 10) === value;
}

export function utc(value: unknown): value is string {
  return typeof value === 'string' && !!moment(value) && day(value.slice(0, 10)) && Number.isFinite(Date.parse(value));
}

function person(value: unknown): Person | null {
  const raw = record(value);
  const id = positiveInteger(raw?.id);
  return id && typeof raw?.name === 'string' ? { id, name: displayText(raw.name) } : null;
}

function run(value: unknown): Run | null {
  const raw = record(value);
  const id = positiveInteger(raw?.id);
  const theme = record(raw?.theme);
  const themeId = positiveInteger(theme?.id);
  const status = STATUSES.find((s) => s === theme?.status);
  const starter = person(raw?.started_by);
  const reviewer = person(raw?.decided_by);
  const alert = positiveInteger(raw?.alert_id);
  if (!raw || !id || !themeId || !status || typeof theme?.name !== 'string' || !starter || !utc(raw.started_at)) return null;
  if (typeof raw.status !== 'string' || !Object.hasOwn(STATES, raw.status)) return null;
  if (raw.alert_id === null ? raw.alert_week !== null : !alert || !day(raw.alert_week)) return null;
  const { decision, reason } = raw;
  if (decision !== null && decision !== 'approved' && decision !== 'rejected') return null;
  if (decision === null ? raw.decided_by !== null : !reviewer) return null;
  if ((raw.status === 'approved' || raw.status === 'rejected') && decision !== raw.status) return null;
  if (decision && ['queued', 'awaiting_approval'].includes(raw.status)) return null;
  if (raw.status === 'failed' || raw.status === 'stopped' ? !code(reason) : reason !== null) return null;
  return {
    id, status: raw.status as RunStatus, reason: code(reason),
    theme: { id: themeId, status, name: displayText(theme.name) },
    started_by: starter, started_at: raw.started_at, decided_by: reviewer, decision,
    alert_id: alert, alert_week: alert ? String(raw.alert_week) : null,
  };
}

export function publicQueue(value: unknown, status?: string) {
  const page = listing(value, run);
  const meta = record(record(value)?.meta);
  const waiting = count(meta?.awaiting_approval);
  const size = positiveInteger(meta?.per_page);
  if (!page || waiting === null || !size || page.rows.length > size) return null;
  if ((!status && waiting > page.total) || (status === 'awaiting_approval' && waiting !== page.total)) return null;
  if (page.rows.some((row, i) => (status && row.status !== status) || (i > 0 && row.id >= page.rows[i - 1].id))) return null;
  return { ...page, waiting };
}

function period(value: unknown): Period | null {
  const raw = record(value);
  const numbers = counts(raw);
  const comments = count(raw?.comments);
  if (!raw || !numbers || comments === null || comments < numbers.mentions ||
      !day(raw.from) || !day(raw.to) || raw.from > raw.to) return null;
  const share = raw.share;
  if (share !== null && typeof share !== 'number') return null;
  if (share === null ? comments !== 0 : !Number.isFinite(share) || !comments ||
      share < 0 || share > 1 || Math.abs(share - numbers.mentions / comments) >= 0.0000001) return null;
  return { ...numbers, comments, from: raw.from, to: raw.to, share };
}

function citation(value: unknown): Evidence | null {
  const raw = record(value);
  const id = positiveInteger(raw?.comment_id);
  if (!raw || !id || typeof raw.deleted !== 'boolean') return null;
  const { quote, date, rating, deleted } = raw;
  if (deleted ? quote !== null : typeof quote !== 'string' || !quote.trim() || Array.from(quote).length > 200) return null;
  if (date !== null && !utc(date)) return null;
  if (rating !== null && (typeof rating !== 'number' || count(rating) === null || rating > 100)) return null;
  return { ...(deleted && raw.note === 'comment deleted' ? { note: 'comment deleted' } : {}), comment_id: id, date, rating, deleted, quote: deleted ? null : String(quote) };
}

function draft(value: unknown): Draft | null {
  const raw = record(value);
  const revision = positiveInteger(raw?.revision);
  const figures = record(raw?.figures);
  const totals = counts(figures);
  const first = period(figures?.first);
  const second = period(figures?.second);
  const evidence = listOf(raw?.evidence, citation);
  const reviewer = person(raw?.reviewer);
  if (!raw || !revision || !first || !second || first.to >= second.from || !totals || !evidence ||
      evidence.length < 2 || evidence.length > 6 || new Set(evidence.map((item) => item.comment_id)).size < 2 ||
      raw.lost_evidence !== evidence.every((item) => item.deleted)) return null;
  const { changed, cause_guess, text, type, status, doubt, reviewed_at } = raw;
  if (status !== 'pending' && status !== 'approved' && status !== 'rejected' && status !== 'cancelled') return null;
  if (status === 'approved' || status === 'rejected' ? !reviewer || !utc(reviewed_at) : raw.reviewer !== null || reviewed_at !== null) return null;
  if (typeof changed !== 'string' || !changed.trim() || typeof cause_guess !== 'string' || !cause_guess.trim() ||
      typeof text !== 'string' || !text.trim() || typeof doubt !== 'boolean' || typeof type !== 'string' || !Object.hasOwn(KINDS, type)) return null;
  return {
    revision, changed, cause_guess, text, doubt, type: type as Draft['type'], status,
    figures: { ...totals, first, second }, evidence, lost_evidence: raw.lost_evidence,
    reviewer, reviewed_at: reviewer ? String(reviewed_at) : null,
  };
}

export function publicInvestigation(value: unknown, id?: number): (Run & { draft: Draft | null }) | null {
  const row = run(value);
  if (!row || (id !== undefined && id !== row.id)) return null;
  const raw = record(value)?.draft;
  if (raw === null) return row.decision || row.status === 'awaiting_approval' ? null : { ...row, draft: null };
  const saved = draft(raw);
  const expected = row.decision ?? (row.status === 'awaiting_approval' ? 'pending' : row.status === 'cancelled' ? 'cancelled' : null);
  if (!saved || saved.status !== expected || saved.reviewer?.id !== row.decided_by?.id) return null;
  return { ...row, draft: saved };
}

export function themeAlerts(value: unknown, theme: number) {
  const raw = record(value);
  if (record(raw?.theme)?.id !== theme) return null;
  return listOf(raw?.alerts, (item) => {
    const alert = record(item);
    const id = positiveInteger(alert?.id);
    return id && day(alert?.week_start) ? { id, week: alert.week_start } : null;
  });
}
