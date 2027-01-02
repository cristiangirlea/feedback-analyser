import { callApi } from './api.ts';
import { one, type Caller, type Read } from './imports.ts';
import { publicQueue, STATES, themeAlerts, type Run } from './investigation-shapes.ts';
import { record } from './shape.ts';

const REASONS: Record<string, string> = {
  steps: 'it reached the step limit', tokens: 'it reached the model token limit', tool_calls: 'it reached the tool call limit',
  age_limit: 'it ran out of time', starter_removed: 'the person who started it left the workspace',
  queue_failed: 'the background job failed', continuations_exhausted: 'it ran out of attempts',
  analyst_not_configured: 'the analysis service is not set up', analyst_refused: 'the analysis service refused the request',
  analyst_failed: 'the analysis service failed', database_unreachable: 'the database could not be reached',
  database_not_configured: 'the database is not set up', tools_not_configured: 'the tools are not set up',
  tools_unauthorised: 'access to the tools was refused', tools_unreachable: 'the tools could not be reached',
  tool_failed: 'a tool failed', tool_busy: 'a tool was busy', tool_arguments: 'a tool received an invalid request',
  tool_invalid_answer: 'a tool gave an invalid answer', model_unreachable: 'the model could not be reached',
  model_not_configured: 'the model is not set up', model_busy: 'the model was busy', model_unavailable: 'the model was unavailable',
  model_refused: 'the model refused the request', model_failed: 'the model failed', model_invalid_answer: 'the model gave an invalid answer',
  theme_gone: 'the theme is gone', comment_gone: 'a comment is gone', invalid_answer: 'the analysis service gave an invalid answer',
  not_paused: 'the investigation was no longer waiting', wrong_run: 'the answer was for a different investigation',
};

// An approved draft stands when the run failed after the decision.
export function canDownload(row: Run) {
  return row.decision === 'approved' && (row.status === 'approved' || row.status === 'failed');
}

export function evidenceText(doubt: boolean) {
  return doubt ? 'The comments disagree: some are negative and some are not.' : 'The figures show no clear disagreement.';
}

export function stateText(row: Run) {
  if (row.status === 'running' && row.decision) return `The draft was ${row.decision} and the investigation is finishing.`;
  if (row.status === 'awaiting_approval') return 'The draft is waiting for approval.';
  if (row.status === 'not_enough_evidence') return 'There was not enough evidence for a draft.';
  if (row.status === 'cancelled') return 'The investigation was cancelled because evidence was deleted.';
  if (row.status === 'approved' || row.status === 'rejected') return `The draft was ${row.status}.`;
  if (row.status === 'queued' || row.status === 'running') return `The investigation is ${row.status}.`;
  const why = row.reason && Object.hasOwn(REASONS, row.reason) ? ` because ${REASONS[row.reason]}` : '';
  if (row.decision) {
    return `The draft was ${row.decision}, but the investigation ${row.status} afterwards${why}.${canDownload(row) ? ' The approved draft can still be downloaded.' : ''}`;
  }
  return `The investigation ${row.status}${why}.`;
}

export function queueQuery(workspace: number, status?: string, cursor?: string) {
  const query = new URLSearchParams({ workspace: String(workspace) });
  if (status && Object.hasOwn(STATES, status)) query.set('status', status);
  if (cursor) query.set('cursor', cursor);
  return query.toString();
}

type Queue = NonNullable<ReturnType<typeof publicQueue>>;

export async function readQueue(caller: Caller, status?: string, cursor?: string, size?: number): Promise<Read<Queue> | { kind: 'invalid' }> {
  const query = new URLSearchParams();
  if (status) query.set('status', status);
  if (cursor) query.set('cursor', cursor);
  if (size) query.set('per_page', String(size));
  const result = await callApi('GET', `/workspaces/${caller.workspaceId}/investigations?${query}`, caller);
  if (result.kind === 'unauthorised') return { kind: 'expired' };
  if (result.kind === 'rate_limited' || result.kind === 'unreachable') return result;
  if (result.kind === 'rejected') {
    if (result.status === 403) return { kind: 'forbidden' };
    if (result.status === 422 && (result.body.code === 'invalid_status' || record(result.body.errors)?.cursor)) return { kind: 'invalid' };
  } else if (result.status === 200) {
    const page = publicQueue(result.body, status);
    if (page) return { kind: 'ok', value: page };
  }
  return { kind: 'unreachable' };
}

export function readAlerts(caller: Caller, theme: number) {
  return one(caller, `/themes/${theme}/trend?weeks=52`, (value) => themeAlerts(value, theme));
}
