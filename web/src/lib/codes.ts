// A page address with a problem code, and the wait only when there is one; a part of the page stays last.
export function withCode(path: string, code: string, wait?: number | null): string {
  const query = new URLSearchParams({ error: code });
  if (typeof wait === 'number') query.set('wait', String(wait));
  const [page, part] = path.split('#');
  return `${page}${page.includes('?') ? '&' : '?'}${query.toString()}${part ? `#${part}` : ''}`;
}
