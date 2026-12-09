// The query string of a page request as it arrived. The production entry writes it, before the
// framework decodes it; the proxy file passes it on to the page under the same name, always its own.
export const REQUEST_QUERY_HEADER = 'x-request-query';
// The name the entry stores its key under; it matches entry/address.mjs.
const KEY = 'CLIENT_ADDRESS_KEY';

// The query the entry wrote, or null when it did not write it (as under `next dev`).
export function entryQuery(headers: Headers): string | null {
  const key = process.env[KEY];
  const value = headers.get(REQUEST_QUERY_HEADER);
  if (!key || value === null) return null;
  // Headers drop the space after the key when the query is empty.
  if (value === key) return '';
  return value.startsWith(`${key} `) ? value.slice(key.length + 1) : null;
}

// One `key=value` part of a query string, its key decoded as a form decodes it; null when it cannot be.
function keyOf(part: string): string | null {
  const at = part.indexOf('=');
  try {
    return decodeURIComponent((at < 0 ? part : part.slice(0, at)).replace(/\+/g, ' '));
  } catch {
    return null;
  }
}

function valueOf(part: string): string | null {
  const at = part.indexOf('=');
  try {
    return at < 0 ? '' : decodeURIComponent(part.slice(at + 1).replace(/\+/g, ' '));
  } catch {
    return null;
  }
}

// The workspace a list address names, the one part of it the site reads itself: absent, unreadable or an id.
export function workspaceOf(query: string): { kind: 'absent' } | { kind: 'unreadable' } | { kind: 'id'; id: number } {
  const given = query.split('&').filter((part) => keyOf(part) === 'workspace');
  if (given.length === 0) return { kind: 'absent' };
  const value = given.length === 1 ? valueOf(given[0]) : null;
  if (value === null || !/^[1-9][0-9]{0,17}$/.test(value) || !Number.isSafeInteger(Number(value))) return { kind: 'unreadable' };
  return { kind: 'id', id: Number(value) };
}

// The query without the named keys and the framework's own cache-busting part, every other byte as it came.
function without(query: string, keys: string[]): string {
  return query
    .split('&')
    .filter((part) => {
      const key = keyOf(part);
      return part !== '' && key !== '_rsc' && (key === null || !keys.includes(key));
    })
    .join('&');
}

export const withoutWorkspace = (query: string): string => without(query, ['workspace']);

// The same filter for the current workspace: a cursor belongs to the list that gave it out, so this one starts at its first page.
export const forCurrentWorkspace = (query: string): string => without(query, ['workspace', 'cursor']);
