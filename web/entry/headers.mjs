// The headers every response carries. The entry sets them before the framework sees a request, so
// its own redirects and errors have them; the configuration and the proxy file use the same values.
export const FIXED_HEADERS = [
  { key: 'X-Content-Type-Options', value: 'nosniff' },
  // Not no-referrer: browsers then send a null Origin on form posts, which the handlers refuse.
  { key: 'Referrer-Policy', value: 'same-origin' },
  { key: 'X-Frame-Options', value: 'DENY' },
  { key: 'Permissions-Policy', value: 'camera=(), microphone=(), geolocation=()' },
];

export const SHARED_POLICY = ["object-src 'none'", "base-uri 'self'", "form-action 'self'", "frame-ancestors 'none'"];

// For a response with no nonce of its own; a page's policy, written by the proxy file, replaces it.
export const BASE_POLICY = ["default-src 'self'", ...SHARED_POLICY].join('; ');
