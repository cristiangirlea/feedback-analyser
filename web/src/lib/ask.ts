import type { ApiResult } from './api.ts';
import { MAX_LABELS } from './import-shapes.ts';
import { EXPIRED_TEXT, FORBIDDEN_TEXT, UNREACHABLE_TEXT, rateLimitText } from './messages.ts';
import { positiveInteger } from './shape.ts';

const questionErrors = {
  invalid_question: 'Enter a question in plain text.',
  question_too_long: 'Shorten the question and try again.',
  question_unmaskable: 'Reword the question without names or contact details.',
};
const filterErrors = {
  invalid_fields: 'Check the filters, including the dates, rating and language.',
  filter_too_broad: 'The theme or labels match more than 100 comments. Narrow the filter by source or date.',
};
const serviceErrors = {
  ask_busy: 'Ask is busy. Wait 5 seconds and try again.',
  masking_failed: 'Names could not be masked. Try again later.',
  embedding_failed: 'The service could not match the meaning of your question. Try again later.',
  search_not_configured: 'Search is not set up. Ask a maintainer to check the settings.',
  search_failed: 'The search failed. Try again later.',
  rerank_failed: 'The service could not rank the comments. Try again later.',
  model_not_configured: 'The answer model is not set up. Ask a maintainer to check the settings.',
  model_unreachable: 'The answer model could not be reached. Try again later.',
  model_busy: 'The answer model is busy. Try again later.',
  model_slow: 'The answer model took too long. Try a narrower filter.',
  model_refused: 'The answer model refused the request. Reword your question and try again.',
  model_invalid_answer: 'The answer could not be checked. Try rewording your question.',
  answer_not_stored: 'The answer could not be saved. Try again later.',
};

export const RATING_ERRORS = {
  invalid_feedback: 'Choose Up or Down to rate the answer.',
  forbidden: FORBIDDEN_TEXT, unreachable: UNREACHABLE_TEXT,
};
const messages = {
  ...questionErrors, ...filterErrors, ...serviceErrors, ...RATING_ERRORS,
  no_embedding_model: 'This workspace is not ready for questions. Ask a maintainer to set up the search model.',
  expired: EXPIRED_TEXT,
  changed: 'The workspace has changed. Open Ask in the right workspace before sending your question.',
  disconnected: 'The connection ended. The answer may still be saved. Check earlier questions before asking again.',
};

export function askCode(result: Exclude<ApiResult, { kind: 'ok' }>) {
  if (result.kind === 'unauthorised') return 'expired';
  if (result.kind === 'rate_limited') return 'rate';
  if (result.kind === 'unreachable') return 'disconnected';
  if (result.status === 403) return 'forbidden';
  const code = result.body.code;
  if (typeof code === 'string') {
    if (result.status === 422 && (Object.hasOwn(questionErrors, code) || Object.hasOwn(filterErrors, code) || code === 'invalid_feedback')) return code;
    if (result.status === 409 && code === 'no_embedding_model') return code;
    if (result.status === 503 && Object.hasOwn(serviceErrors, code)) return code;
  }
  return 'unreachable';
}

export function askProblem(code: unknown, wait: number | null = null) {
  if (code === 'rate') return { message: rateLimitText(wait), field: null };
  if (typeof code !== 'string' || !Object.hasOwn(messages, code)) return null;
  const field = Object.hasOwn(questionErrors, code) ? 'question' : Object.hasOwn(filterErrors, code) ? 'filters' : null;
  return { message: messages[code as keyof typeof messages], field };
}

const fields = ['source', 'import', 'from', 'to', 'rating', 'language', 'theme', 'theme_sentiment'];

export function readAsk(input: Record<string, unknown>) {
  const { question } = input;
  if (typeof question !== 'string' || !question.trim() || question.includes('\0')) return null;
  const values: Record<string, unknown> = { question };
  const labels: { name: string; value: string }[] = [];
  for (const [field, value] of Object.entries(input)) {
    if (field === 'question' || field === 'workspace') continue;
    if (typeof value !== 'string') return null;
    if (!fields.includes(field)) {
      if (!/^label\[[0-4]\]\[(name|value)\]$/.test(field)) return null;
      continue;
    }
    if (value === '') continue;
    if (['source', 'import', 'theme'].includes(field) && !(field === 'theme' && value === 'none')) {
      if (!/^[1-9]\d*$/.test(value) || !positiveInteger(Number(value))) return null;
      values[field] = Number(value);
    } else if (field === 'rating') {
      if (!/^-?\d+$/.test(value) || !Number.isSafeInteger(Number(value))) return null;
      values.rating = Number(value);
    } else values[field] = value;
  }
  for (let n = 0; n < MAX_LABELS; n++) {
    const name = input[`label[${n}][name]`];
    const value = input[`label[${n}][value]`];
    if (name === undefined && value === undefined) continue;
    if (n !== labels.length || typeof name !== 'string' || !name || typeof value !== 'string' || !value ||
        labels.some((label) => label.name === name)) return null;
    labels.push({ name, value });
  }
  if (labels.length) values.label = labels;
  return values;
}

export function readRating(input: Record<string, unknown>) {
  const { feedback } = input;
  if (Object.keys(input).length !== 1 || (feedback !== 'up' && feedback !== 'down' && feedback !== 'remove')) return null;
  return { feedback: feedback === 'remove' ? null : feedback };
}
