import { UNREACHABLE_TEXT, rateLimitText } from './messages.ts';

// Why the API did not answer a request made with the session's token.
export type Failure =
  | { kind: 'expired' }
  | { kind: 'rate_limited'; retryAfter: number | null }
  | { kind: 'unreachable' };

export const SIGN_IN_AGAIN = '/login?expired=1';

// What a page shows for a failure. Nothing at all for a refused token: wherever in the render
// the API's 401 arrives, the person goes to sign-in, where the cookie is cleared.
export function failureText(failure: Failure): string | null {
  if (failure.kind === 'expired') return null;
  return failure.kind === 'rate_limited' ? rateLimitText(failure.retryAfter) : UNREACHABLE_TEXT;
}
