import { NextResponse } from 'next/server';
import { siteOrigin } from './config';
import { parseForm } from './form';
import { originAllowed } from './origin';
import { record } from './shape';

// A browser sends Origin on every POST; it must be this site's configured origin, whatever Host says.
export function isSameOrigin(request: Request): boolean {
  return originAllowed(request.headers.get('origin'), siteOrigin());
}

export function json(body: unknown, status = 200, headers: Record<string, string> = {}): NextResponse {
  return NextResponse.json(body, { status, headers: { 'Cache-Control': 'no-store', ...headers } });
}

export function refuseForeignOrigin(): NextResponse {
  return json({ error: 'origin', message: 'This request did not come from this site.' }, 403);
}

// A relative redirect after a form post; 303 turns the next request into a GET.
export function see(location: string): NextResponse {
  return new NextResponse(null, { status: 303, headers: { Location: location, 'Cache-Control': 'no-store' } });
}

export type InputKind = 'json' | 'form';
export type Input = { kind: InputKind; values: Record<string, unknown> };

const CONTENT_TYPES: Record<string, InputKind> = {
  'application/json': 'json',
  'application/x-www-form-urlencoded': 'form',
};
// Far above an email, a password and an id; anything longer is not one of this site's forms.
const BODY_LIMIT_BYTES = 8 * 1024;

async function readText(request: Request, limit: number): Promise<string | 'too_large' | 'malformed'> {
  if (!request.body) return '';
  const reader = request.body.getReader();
  const decoder = new TextDecoder('utf-8', { fatal: true });
  let text = '';
  let size = 0;
  try {
    for (;;) {
      const { done, value } = await reader.read();
      if (done) break;
      size += value.byteLength;
      if (size > limit) {
        await reader.cancel();
        return 'too_large';
      }
      text += decoder.decode(value, { stream: true });
    }
    return text + decoder.decode();
  } catch {
    return 'malformed';
  }
}

// The body of a handler's request, or the 4xx that says why it was not read; never an exception.
export async function readInput(request: Request, accepted: InputKind[], limit = BODY_LIMIT_BYTES): Promise<Input | NextResponse> {
  const type = (request.headers.get('content-type') ?? '').split(';')[0].trim().toLowerCase();
  const kind = CONTENT_TYPES[type];
  if (!kind || !accepted.includes(kind)) {
    return json({ error: 'content_type', message: 'This kind of request is not accepted here.' }, 415);
  }

  const text = await readText(request, limit);
  if (text === 'too_large') return json({ error: 'too_large', message: 'This request is too long.' }, 413);
  const malformed = json({ error: 'malformed', message: 'This request could not be read.' }, 400);
  if (text === 'malformed') return malformed;

  if (kind === 'form') {
    const values = parseForm(text);
    return values ? { kind, values } : malformed;
  }
  try {
    const values = record(JSON.parse(text));
    return values ? { kind, values } : malformed;
  } catch {
    return malformed;
  }
}

// A positive whole number from a JSON number or a form's digits; null for anything else.
export function idFrom(value: unknown): number | null {
  const number = typeof value === 'string' && /^[1-9][0-9]{0,17}$/.test(value) ? Number(value) : value;
  return typeof number === 'number' && Number.isSafeInteger(number) && number > 0 ? number : null;
}
