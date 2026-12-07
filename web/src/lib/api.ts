import { apiBase } from './config.ts';

// The body of a refusal stays on the server: handlers read its status and named keys, and write their own answer.
export type ApiResult =
  | { kind: 'ok'; status: number; body: Record<string, unknown> }
  | { kind: 'unauthorised' }
  | { kind: 'rate_limited'; retryAfter: number }
  | { kind: 'rejected'; status: number; body: Record<string, unknown> }
  | { kind: 'unreachable' };

const TIMEOUT_MS = 10_000;
const LONGEST_WAIT_SECONDS = 3600;

// One call to the API from the server; the bearer token is added here and nowhere else.
export async function callApi(
  method: string,
  path: string,
  options: { token?: string; json?: unknown; address?: string } = {},
): Promise<ApiResult> {
  const headers: Record<string, string> = { Accept: 'application/json' };
  if (options.token) headers.Authorization = `Bearer ${options.token}`;
  if (options.json !== undefined) headers['Content-Type'] = 'application/json';
  // The browser's address, so the API can count its limits per person and not per front end.
  if (options.address) headers['X-Forwarded-For'] = options.address;

  let response: Response;
  try {
    response = await fetch(`${apiBase()}/api/v1${path}`, {
      method,
      headers,
      body: options.json === undefined ? undefined : JSON.stringify(options.json),
      cache: 'no-store',
      redirect: 'manual',
      signal: AbortSignal.timeout(TIMEOUT_MS),
    });
  } catch {
    return { kind: 'unreachable' };
  }

  if (response.status === 429) {
    const wait = Number.parseInt(response.headers.get('retry-after') ?? '', 10);
    return { kind: 'rate_limited', retryAfter: Number.isFinite(wait) && wait > 0 ? Math.min(wait, LONGEST_WAIT_SECONDS) : 60 };
  }
  if (response.status >= 500 || (response.status >= 300 && response.status < 400)) {
    return { kind: 'unreachable' };
  }

  // The status decides before any body is read: a 401 for a token is a refused token, whatever came with it.
  if (response.status === 401 && options.token) return { kind: 'unauthorised' };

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
