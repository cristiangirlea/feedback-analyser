import assert from 'node:assert/strict';
import { afterEach, test } from 'node:test';
import { callApi, download, forwardUpload } from './api.ts';

const realFetch = globalThis.fetch;
afterEach(() => {
  globalThis.fetch = realFetch;
});

// The API answers with a status and a body of the test's choosing.
function answer(status: number, body: string | null, headers: Record<string, string> = {}): void {
  globalThis.fetch = async () => new Response(body, { status, headers });
}

test('a 401 for a token is a refused token, whatever its body', async () => {
  for (const body of [null, '', '<html>Unauthorised</html>', '[1]', '{"message":"Unauthenticated."}']) {
    answer(401, body);
    assert.deepEqual(await callApi('GET', '/me', { token: 'fba_a_b' }), { kind: 'unauthorised' }, String(body));
  }
});

test('a 401 without a token is a refusal with its status, body or not', async () => {
  answer(401, '');
  assert.deepEqual(await callApi('POST', '/login', { json: {} }), { kind: 'rejected', status: 401, body: {} });
  answer(401, '{"message":"x"}');
  assert.deepEqual(await callApi('POST', '/login', { json: {} }), { kind: 'rejected', status: 401, body: { message: 'x' } });
});

test('a limit carries the delay the API gave, capped at an hour, and none when it gave none it can keep to', async () => {
  for (const [header, expected] of [
    ['17', 17],
    [' 5 ', 5],
    ['1', 1],
    ['007', 7],
    ['7200', 3600],
  ] as const) {
    answer(429, '', { 'Retry-After': header });
    assert.deepEqual(await callApi('POST', '/login', { json: {} }), { kind: 'rate_limited', retryAfter: expected }, header);
  }
  answer(429, '');
  assert.deepEqual(await callApi('POST', '/login', { json: {} }), { kind: 'rate_limited', retryAfter: null });
  // A date, a negative, a zero, a fraction, words, a number with trailing text and one too long are all unusable.
  for (const header of ['Wed, 21 Oct 2026 07:28:00 GMT', '-5', '0', '2.5', 'soon', '30s', '1e3', '9999999999']) {
    answer(429, '', { 'Retry-After': header });
    assert.deepEqual(await callApi('POST', '/login', { json: {} }), { kind: 'rate_limited', retryAfter: null }, header);
  }
});

test('a success that cannot be read is not a success', async () => {
  for (const body of ['', 'not json', '[1]', '"text"']) {
    answer(200, body);
    assert.deepEqual(await callApi('GET', '/me', { token: 'fba_a_b' }), { kind: 'unreachable' }, body);
  }
  answer(204, null);
  assert.deepEqual(await callApi('POST', '/logout', { token: 'fba_a_b' }), { kind: 'ok', status: 204, body: {} });
});

test('a limit, a redirect and a server error are told by status alone', async () => {
  answer(429, '', { 'Retry-After': '17' });
  assert.deepEqual(await callApi('GET', '/me', { token: 'fba_a_b' }), { kind: 'rate_limited', retryAfter: 17 });
  answer(503, '{"message":"x"}');
  assert.deepEqual(await callApi('GET', '/me', { token: 'fba_a_b' }), { kind: 'unreachable' });
  globalThis.fetch = async () => {
    throw new Error('connection refused');
  };
  assert.deepEqual(await callApi('GET', '/me', { token: 'fba_a_b' }), { kind: 'unreachable' });
});

test('the browser address goes out in X-Forwarded-For and the token as a bearer', async () => {
  let sent: Headers = new Headers();
  globalThis.fetch = async (_input, init) => {
    sent = new Headers(init?.headers);
    return new Response('{}', { status: 200 });
  };
  await callApi('GET', '/me', { token: 'fba_a_b', address: '198.51.100.7' });
  assert.equal(sent.get('x-forwarded-for'), '198.51.100.7');
  assert.equal(sent.get('authorization'), 'Bearer fba_a_b');
  await callApi('GET', '/me', {});
  assert.equal(sent.get('x-forwarded-for'), null);
});

test('an upload goes on as a stream with the length the browser declared', async () => {
  let sent: Headers = new Headers();
  let streamed = false;
  globalThis.fetch = async (_input, init) => {
    sent = new Headers(init?.headers);
    streamed = init?.body instanceof ReadableStream;
    return new Response('{"data":{}}', { status: 201 });
  };
  const body = new ReadableStream<Uint8Array>({ start: (c) => { c.enqueue(new Uint8Array(3)); c.close(); } });
  const result = await forwardUpload('/workspaces/1/sources/2/imports', { token: 'fba_a_b', contentType: 'multipart/form-data; boundary=x', length: 3, body });
  assert.equal(result.kind, 'ok');
  assert.equal(streamed, true);
  assert.equal(sent.get('content-length'), '3');
  assert.equal(sent.get('content-type'), 'multipart/form-data; boundary=x');
});

test('a workspace download hands on the live stream and the client can cancel it', async () => {
  const controller = new AbortController();
  const request = new Request('https://example.invalid/workspaces/1/export', { signal: controller.signal });
  let upstream: AbortSignal | null | undefined;
  const body = new ReadableStream<Uint8Array>();
  globalThis.fetch = async (_, options) => {
    upstream = options?.signal;
    return new Response(body);
  };
  const response = await download('/workspaces/1/export', { token: 'fba_a_b' }, request);
  assert.ok(response instanceof Response);
  assert.equal(response.body, body);
  assert.equal(body.locked, false);
  assert.equal(upstream?.aborted, false);
  controller.abort();
  assert.equal(upstream?.aborted, true);
  await body.cancel();
});
