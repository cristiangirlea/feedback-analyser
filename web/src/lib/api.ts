import { apiBase } from './config.ts';

// The body of a refusal stays on the server: handlers read its status and named keys, and write their own answer.
export type ApiResult =
  | { kind: 'ok'; status: number; body: Record<string, unknown> }
  | { kind: 'unauthorised' }
  // No delay when the API named none it can keep to: the page then names no time either.
  | { kind: 'rate_limited'; retryAfter: number | null }
  | { kind: 'rejected'; status: number; body: Record<string, unknown> }
  | { kind: 'unreachable' };

const TIMEOUT_MS = 10_000;
// The deadline covers the whole workspace download, including a slow reader.
// Longer than the API's own limit for one export (limits.exports.seconds).
const EXPORT_TIMEOUT_MS = 630_000;
// Asking can use the full masking, search and writing budgets in succession.
const ASK_TIMEOUT_MS = 300_000;
// The API gives the bridge 30 seconds to mask a name.
const RENAME_TIMEOUT_MS = 40_000;
// A file takes longer than a form: it is read and hashed whole before the API answers.
const UPLOAD_TIMEOUT_MS = 120_000;
const LONGEST_WAIT_SECONDS = 3600;

function headersFor(options: { token?: string; address?: string }): Record<string, string> {
  const headers: Record<string, string> = { Accept: 'application/json' };
  if (options.token) headers.Authorization = `Bearer ${options.token}`;
  // The browser's address, so the API can count its limits per person and not per front end.
  if (options.address) headers['X-Forwarded-For'] = options.address;
  return headers;
}

async function interpret(response: Response, withToken: boolean, readServiceCode = false): Promise<ApiResult> {
  if (response.status === 429) {
    const header = response.headers.get('retry-after')?.trim() ?? '';
    const wait = /^[0-9]{1,9}$/.test(header) ? Number(header) : 0;
    return { kind: 'rate_limited', retryAfter: wait > 0 ? Math.min(wait, LONGEST_WAIT_SECONDS) : null };
  }
  if ((response.status >= 500 && !(readServiceCode && response.status === 503)) || (response.status >= 300 && response.status < 400)) {
    return { kind: 'unreachable' };
  }

  // The status decides before any body is read: a 401 for a token is a refused token, whatever came with it.
  if (response.status === 401 && withToken) return { kind: 'unauthorised' };

  let body: unknown = {};
  try {
    body = response.status === 204 ? {} : await response.json();
  } catch {
    body = null;
  }
  const fields = typeof body === 'object' && body !== null && !Array.isArray(body) ? (body as Record<string, unknown>) : null;

  // A success must be readable; a refusal is told by its status, and its body may be empty.
  if (response.ok) return fields ? { kind: 'ok', status: response.status, body: fields } : { kind: 'unreachable' };
  return { kind: 'rejected', status: response.status, body: fields ?? {} };
}

// One call to the API from the server; the bearer token is added here and nowhere else.
export async function callApi(
  method: string,
  path: string,
  options: { token?: string; json?: unknown; address?: string; rename?: boolean } = {},
): Promise<ApiResult> {
  const asking = method === 'POST' && /^\/workspaces\/[1-9]\d*\/questions$/.test(path);
  const erasing = method === 'DELETE' && /^\/workspaces\/[1-9]\d*$/.test(path);
  const headers = headersFor(options);
  if (options.json !== undefined) headers['Content-Type'] = 'application/json';

  let response: Response;
  try {
    response = await fetch(`${apiBase()}/api/v1${path}`, {
      method,
      headers,
      body: options.json === undefined ? undefined : JSON.stringify(options.json),
      cache: 'no-store',
      redirect: 'manual',
      signal: AbortSignal.timeout(asking ? ASK_TIMEOUT_MS : erasing ? UPLOAD_TIMEOUT_MS : options.rename ? RENAME_TIMEOUT_MS : TIMEOUT_MS),
    });
  } catch {
    return { kind: 'unreachable' };
  }

  const result = await interpret(response, Boolean(options.token), asking || erasing || options.rename);
  if (result.kind === 'rejected' && result.status === 503 && !asking && !erasing && result.body.code !== 'masking_failed') return { kind: 'unreachable' };
  return result;
}

/**
 * Hands a multipart body on to the API as a stream: it is never held whole in this server's
 * memory, and never parsed here. The content type carries the boundary, so it goes on as it came.
 */
export async function forwardUpload(
  path: string,
  options: { token: string; address?: string; contentType: string; length: number; body: ReadableStream<Uint8Array> },
): Promise<ApiResult> {
  let response: Response;
  try {
    response = await fetch(`${apiBase()}/api/v1${path}`, {
      method: 'POST',
      // The length the browser declared and the handler checked: the API's FastCGI needs one, so the proxy need not hold the body to count it.
      headers: { ...headersFor(options), 'Content-Type': options.contentType, 'Content-Length': String(options.length) },
      body: options.body,
      // A streamed request body needs this in Node's fetch.
      duplex: 'half',
      cache: 'no-store',
      redirect: 'manual',
      signal: AbortSignal.timeout(UPLOAD_TIMEOUT_MS),
    } as RequestInit & { duplex: 'half' });
  } catch {
    return { kind: 'unreachable' };
  }

  return interpret(response, true);
}

export async function download(
  path: string, options: { token: string; address?: string }, request?: Request,
): Promise<Response | Exclude<ApiResult, { kind: 'ok' }>> {
  try {
    const response = await fetch(`${apiBase()}/api/v1${path}`, {
      method: request?.method ?? 'GET',
      headers: headersFor(options), cache: 'no-store', redirect: 'manual',
      signal: request ? AbortSignal.any([request.signal, AbortSignal.timeout(EXPORT_TIMEOUT_MS)]) : AbortSignal.timeout(TIMEOUT_MS),
    });
    if (response.status === 200) return response;
    const failure = await interpret(response, true);
    if (failure.kind !== 'ok') return failure;
  } catch {
    return { kind: 'unreachable' };
  }
  return { kind: 'unreachable' };
}
