import { BASE_POLICY, FIXED_HEADERS, SHARED_POLICY } from '../../entry/headers.mjs';

export { BASE_POLICY, FIXED_HEADERS };

// A page's policy: scripts and styles only with the nonce of this one response.
export function noncePolicy(nonce: string, development: boolean): string {
  return [
    "default-src 'self'",
    `script-src 'self' 'nonce-${nonce}' 'strict-dynamic'${development ? " 'unsafe-eval'" : ''}`,
    `style-src 'self' 'nonce-${nonce}'`,
    "img-src 'self' data:",
    "font-src 'self'",
    "connect-src 'self'",
    ...SHARED_POLICY,
  ].join('; ');
}
