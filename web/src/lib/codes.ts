// A page address with a problem code, and the wait only when there is one.
export function withCode(path: string, code: string, wait?: number | null): string {
  const query = new URLSearchParams({ error: code });
  if (typeof wait === 'number') query.set('wait', String(wait));
  return `${path}${path.includes('?') ? '&' : '?'}${query.toString()}`;
}
