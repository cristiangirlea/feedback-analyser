const EXAMPLE = 'https://feedback.example.invalid';

// The site's own origin as a browser writes it: scheme, host and port, nothing after them.
export function parseSiteOrigin(value: string | undefined): string {
  if (!value) throw new Error(`SITE_ORIGIN is not set; it is this site's own origin, such as ${EXAMPLE}`);
  let url: URL;
  try {
    url = new URL(value);
  } catch {
    throw new Error(`SITE_ORIGIN is not an origin; it needs a scheme and a host, such as ${EXAMPLE}`);
  }
  if ((url.protocol !== 'https:' && url.protocol !== 'http:') || url.origin !== value) {
    throw new Error(`SITE_ORIGIN must be written exactly as a browser sends it: http or https, the host in lower case, a port only when it is not the default, and nothing after it, such as ${EXAMPLE}`);
  }
  return value;
}

// Exact text only: no Origin, "null", another scheme, host or port are all somebody else.
export function originAllowed(origin: string | null, site: string): boolean {
  return origin !== null && origin === site;
}
