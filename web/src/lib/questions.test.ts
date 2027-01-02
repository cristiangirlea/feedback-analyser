import assert from 'node:assert/strict';
import { test } from 'node:test';
import { callApi } from './api.ts';
import { askCode, askProblem, readAsk, readRating } from './ask.ts';
import { withCode } from './codes.ts';
import { appliedQuery, filterQuery } from './comment-shapes.ts';
import { publicQuestion, questionList } from './question-shapes.ts';
import { formOf, sentForm } from './sent-filter.ts';

const row = { id: 8, masked_question: 'Why [PERSON]?', outcome: 'answered', feedback: null, created_at: '2026-10-10T10:20:30Z' };
const filters = { source: null, import: null, rating: 0, from: null, to: null, language: null, label: [], theme: null, theme_sentiment: null };
const citation = { number: 1, comment_id: 24, quote: 'Late', date: null, rating: 3, source_name: 'Shop', deleted: false };
const figures = {
  cited: { count: 1, query: 'question=8&part=cited' }, read: { count: 2, query: 'question=8&part=read' },
  in_filters: { count: 4, query: 'rating=0' },
};
const detail = {
  ...row, filters, retrieval_mode: 'vector', confidence: 'medium', figures, lost_evidence: false,
  claims: [{ text: '  Late.\nAgain. ', citations: [1] }, { text: 'Also late.', citations: [1] }], citations: [citation],
};

test('question history requires a whole ordered page of recognised rows', () => {
  const page = { data: [{ ...row, extra: true }, { ...row, id: 7 }], meta: { total: 3, per_page: 2, next_cursor: 'opaque' } };
  assert.deepEqual(questionList(page), { rows: [row, { ...row, id: 7 }], total: 3, next: 'opaque' });
  for (const change of [{ id: 9 }, { outcome: 'toString' }, { feedback: 'bad' }, { created_at: 'yesterday' }, { masked_question: '' }]) {
    assert.equal(questionList({ ...page, data: [row, { ...row, id: 7, ...change }] }), null);
  }
  assert.equal(questionList({ ...page, meta: { ...page.meta, next_cursor: [] } }), null);
});

test('a claim keeps exact text and must point to checked evidence', () => {
  const answer = publicQuestion(detail, 8);
  assert.deepEqual(answer?.claims, detail.claims);
  assert.equal(answer?.confidence, 'medium');
  assert.equal(publicQuestion(detail, 9), null);
  for (const change of [
    { claims: [] }, { claims: [{ text: 'Late', citations: [] }] }, { claims: [{ text: 'Late', citations: [2] }] },
    { citations: [{ ...citation, deleted: true }] }, { citations: [{ ...citation, number: 3 }] },
    { lost_evidence: true }, { confidence: 'certain' }, { retrieval_mode: 'constructor' },
    { filters: { ...filters, from: 'invalid' } }, { filters: { ...filters, theme_sentiment: 'mixed' } },
  ]) assert.equal(publicQuestion({ ...detail, ...change }), null);
});

test('figures stay bound to the question and filters, including discarded and empty filters', () => {
  for (const change of [
    { read: { count: 2, query: 'question=7&part=read' } }, { cited: figures.read },
    { read: { count: -1, query: figures.read.query } }, { in_filters: { count: 4, query: null } },
    { in_filters: { count: 4, query: 'rating=0&workspace=5' } }, { in_filters: { count: 4, query: 'https://example.invalid/' } },
  ]) assert.equal(publicQuestion({ ...detail, figures: { ...figures, ...change } }), null);
  assert.ok(publicQuestion({ ...detail, filters: { ...filters, rating: null }, figures: { ...figures, in_filters: { count: 4, query: '' } } }));
  for (const [change, query] of [
    [{ theme: 'none' }, 'theme=none&rating=0'], [{ import: 7, rating: -2 }, 'import=7&rating=-2'],
    [{ theme: 4, theme_sentiment: 'mixed', rating: null, label: [{ name: 'a]b', value: 'the web' }] },
      'theme=4&theme_sentiment=mixed&label%5B0%5D%5Bname%5D=a%5Db&label%5B0%5D%5Bvalue%5D=the+web'],
  ] as const) {
    const given = publicQuestion({ ...detail, filters: { ...filters, ...change }, figures: { ...figures, in_filters: { count: 4, query } } });
    assert.equal(given?.figures.in_filters.query, query);
  }
  const refusal = {
    ...detail, filters: { ...filters, label: null }, outcome: 'nothing_found', confidence: null, claims: [], citations: [],
    figures: { cited: { ...figures.cited, count: 0 }, read: { ...figures.read, count: 0 }, in_filters: { count: 0, query: null } },
  };
  assert.equal(publicQuestion(refusal)?.figures.in_filters.query, null);
  assert.equal(publicQuestion({ ...refusal, confidence: 'low' }), null);
  assert.equal(publicQuestion({ ...refusal, figures: { ...refusal.figures, in_filters: figures.in_filters } }), null);
});

test('question comment lists keep both parts through filters, refusals and cursors and exclude words', () => {
  const raw = { ...filters, question: 8, part: 'read', q: null, cursor: 'next', sort: 'id' };
  const page = appliedQuery(raw)!;
  const query = filterQuery(page.filter, page.cursor).toString();
  assert.equal(query, 'question=8&part=read&rating=0&cursor=next');
  assert.deepEqual(sentForm(query), formOf(page.filter));
  for (const change of [{ q: 'late' }, { part: 'all' }, { question: 0 }, { part: undefined }, { question: undefined }, { sort: 'best_match' }]) {
    assert.equal(appliedQuery({ ...raw, ...change }), null);
  }
});

test('Ask reads the question only from its field and carries numeric filters, unassigned and exact labels', () => {
  const question = '  What about 🧵? ';
  const form = {
    question, workspace: '8', source: '12', import: '7', from: '2026-10-10', to: '', rating: '0',
    theme: 'none', theme_sentiment: 'mixed', language: 'en', 'label[0][name]': 'a]b', 'label[0][value]': ' web ',
  };
  assert.deepEqual(readAsk(form), {
    question, source: 12, import: 7, from: form.from, rating: 0, theme: 'none', theme_sentiment: 'mixed',
    language: 'en', label: [{ name: 'a]b', value: ' web ' }],
  });
  assert.deepEqual(readAsk({ question, theme: '4' }), { question, theme: 4 });
  for (const change of [{ question: '  ' }, { question: 3 }, { question: '\0' }, { q: 'late' }, { part: 'cited' },
    { rating: '1.2' }, { theme: '0' }, { 'label[1][name]': 'odd' }, { 'label[5][value]': 'odd' }]) {
    assert.equal(readAsk({ ...form, ...change }), null);
  }
  assert.deepEqual(readRating({ feedback: 'remove' }), { feedback: null });
  assert.deepEqual(readRating({ feedback: 'down' }), { feedback: 'down' });
  assert.equal(readRating({ feedback: 'up', question }), null);
  assert.equal(readRating({ feedback: 'no' }), null);
});

test('each refusal needs its own status and gives only site words, a field or a wait', () => {
  const codes = {
    422: 'invalid_fields invalid_question question_too_long question_unmaskable filter_too_broad invalid_feedback',
    409: 'no_embedding_model',
    503: 'ask_busy masking_failed embedding_failed search_not_configured search_failed rerank_failed model_not_configured model_unreachable model_busy model_slow model_refused model_invalid_answer answer_not_stored',
  };
  for (const [status, codesAtStatus] of Object.entries(codes)) {
    for (const code of codesAtStatus.split(' ')) {
      const result = { kind: 'rejected' as const, status: Number(status), body: { code, message: 'private' } };
      assert.equal(askCode(result), code);
      assert.equal(askCode({ ...result, status: 400 }), 'unreachable');
      const problem = askProblem(code);
      assert.ok(problem?.message);
      assert.doesNotMatch(problem.message, /private/);
    }
  }
  assert.equal(askProblem('constructor'), null);
  assert.equal(askProblem('filter_too_broad')?.field, 'filters');
  assert.equal(askProblem('question_too_long')?.field, 'question');
  assert.match(askProblem('ask_busy')!.message, /5 seconds/);
  assert.match(askProblem('rate', 17)!.message, /17 seconds/);
  assert.equal(askCode({ kind: 'unreachable' }), 'disconnected');
});

test('a problem code goes before the part of the page it returns to', () => {
  assert.equal(withCode('/ask/5#rating', 'rate', 17), '/ask/5?error=rate&wait=17#rating');
  assert.equal(withCode('/comments?workspace=2', 'forbidden'), '/comments?workspace=2&error=forbidden');
});

test('only submitting a question waits beyond four minutes and reads Ask service codes', async (t) => {
  const timeout = t.mock.method(AbortSignal, 'timeout');
  t.mock.method(globalThis, 'fetch', async () => new Response('{"code":"model_busy"}', { status: 503 }));
  const path = '/workspaces/7/questions';
  const ask = await callApi('POST', path);
  assert.equal(ask.kind, 'rejected');
  assert.ok(timeout.mock.calls[0].arguments[0] > 240_000);
  for (const [method, url] of [['GET', path], ['PUT', `${path}/5/feedback`], ['POST', '/workspaces/7/sources']]) {
    assert.equal((await callApi(method, url)).kind, 'unreachable');
    assert.equal(timeout.mock.calls.at(-1)?.arguments[0], 10_000);
  }
});

test('a deleted comment keeps a true note in an answer', () => {
  const lost = { ...citation, deleted: true, quote: null, source_name: null, rating: null, note: 'comment deleted' };
  const answer = publicQuestion({ ...detail, citations: [lost], lost_evidence: true,
    figures: { ...figures, cited: { ...figures.cited, count: 0 } } });
  assert.equal(answer?.citations[0].note, 'comment deleted');
});
