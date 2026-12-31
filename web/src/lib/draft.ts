import type { ApiResult } from './api.ts';
import { KINDS, type Draft } from './investigation-shapes.ts';
import { EXPIRED_TEXT, FORBIDDEN_TEXT, UNREACHABLE_TEXT, rateLimitText } from './messages.ts';
import { positiveInteger, record } from './shape.ts';

export const LABELS = { changed: 'What changed', cause_guess: 'Possible cause (a guess)', type: 'Kind of action', text: 'Action text' };
export const LIMITS = { changed: 360, cause_guess: 300, text: 1200 };
export type Problem = { message: string; field?: string; index?: number; current?: boolean; queue?: boolean; expired?: boolean };
type Edit = Pick<Draft, 'revision' | 'type' | 'changed' | 'cause_guess' | 'text'> & { evidence: { comment_id: number; quote: string }[] };
const INVALID = { message: 'Check the draft fields and try again.' };
const EVIDENCE = { field: 'evidence', message: 'Use two to six quotes from at least two different comments.' };
const REVISION = { message: 'Open the latest draft to check its revision.', current: true };

// A text box turns the line ends of a stored quote into plain ones, and an edited quote still has to match the comment.
export function exactQuote(quote: string, stored?: string | null) {
  return quote !== stored && stored?.includes('\r\n') ? quote.replace(/\r?\n/g, '\r\n') : quote;
}

export function readEdit(input: Record<string, unknown>): { edit: Edit } | { problem: Problem } {
  const { type, changed, cause_guess, text } = input;
  const revision = positiveInteger(input.revision);
  if (!revision) return { problem: REVISION };
  if (typeof type !== 'string' || !Object.hasOwn(KINDS, type) || typeof changed !== 'string' ||
      typeof cause_guess !== 'string' || typeof text !== 'string') return { problem: INVALID };
  if (!Array.isArray(input.evidence) || input.evidence.length < 2 || input.evidence.length > 6) return { problem: EVIDENCE };
  const evidence: Edit['evidence'] = [];
  for (const [index, item] of input.evidence.entries()) {
    const row = record(item);
    const id = typeof row?.comment_id === 'string' && /^[1-9][0-9]{0,17}$/.test(row.comment_id) && positiveInteger(Number(row.comment_id));
    if (!id) return { problem: { index, field: 'comment', message: 'Enter the comment ID.' } };
    if (typeof row?.quote !== 'string' || !row.quote.trim() || Array.from(row.quote).length > 200) {
      return { problem: { index, field: 'quote', message: 'Give an exact quote of up to 200 characters.' } };
    }
    evidence.push({ comment_id: id, quote: row.quote });
  }
  if (new Set(evidence.map((row) => row.comment_id)).size < 2) return { problem: EVIDENCE };
  return { edit: { revision, type: type as Edit['type'], changed, cause_guess, text, evidence } };
}

export function readDecision(input: Record<string, unknown>) {
  const revision = positiveInteger(input.revision);
  return revision && input.confirm === 'yes' && Object.keys(input).length === 2 ? { revision } : null;
}

export function draftProblem(result: Exclude<ApiResult, { kind: 'ok' }>): Problem {
  if (result.kind === 'unauthorised') return { message: EXPIRED_TEXT, expired: true };
  if (result.kind === 'rate_limited') return { message: rateLimitText(result.retryAfter) };
  if (result.kind === 'unreachable') return { message: UNREACHABLE_TEXT };
  const { status, body } = result;
  if (status === 403) return { message: FORBIDDEN_TEXT };
  if (status === 404) return { message: 'This investigation is not in the workspace you are signed in to now. Your changes are still on this page.' };
  if (status === 409) {
    if (body.code === 'stale_revision' && positiveInteger(body.revision)) {
      return { message: 'This draft was saved again after you opened it, perhaps by you. Nothing was changed now.', current: true };
    }
    if (body.code === 'not_awaiting_approval') return { message: 'This draft is no longer waiting for approval.', current: true };
    if (body.code === 'investigation_in_progress') return { message: 'Another investigation is running for this theme.', queue: true };
  }
  if (status === 422) {
    if (body.code === 'invalid_fields') return INVALID;
    if (body.code === 'invalid_revision') return REVISION;
    if (body.code === 'invalid_evidence') return EVIDENCE;
    if (body.code === 'invalid_quote' && typeof body.index === 'number' && Number.isInteger(body.index) && body.index >= 0 && body.index < 6) {
      return { index: body.index, field: 'quote', message: 'Check the comment ID and copy the quote exactly from the comment.' };
    }
    if (body.code === 'invalid_brief') {
      if (body.field === null) return INVALID;
      if (typeof body.field === 'string' && Object.hasOwn(LABELS, body.field)) {
        const field = body.field as keyof typeof LABELS;
        if (field === 'type') return { field, message: 'Choose the kind of action.' };
        const kind = field === 'text' ? 'plain text' : 'plain text on one line';
        return { field, message: `Check “${LABELS[field]}”. Use ${kind} without links, up to ${LIMITS[field].toLocaleString('en-GB')} characters. Labels that replace personal details count too.` };
      }
    }
  }
  if (status === 503 && body.code === 'masking_failed') return { message: 'The service could not mask the draft. Nothing was saved. Try again later.' };
  return { message: UNREACHABLE_TEXT };
}
