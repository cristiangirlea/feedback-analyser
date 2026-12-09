// The query string of a request as it arrived, before the framework decodes and writes it again,
// which turns bytes that are no UTF-8 into replacement characters.

export const REQUEST_QUERY_HEADER = 'x-request-query';

// The bytes a fetch would encode itself in a query; encoded here, so what is forwarded is what came.
const ENCODED = /[^\x21\x24-\x26\x28-\x3b\x3d\x3f-\x7e]/g;

// Node reads the request line as Latin-1, one character for each byte.
export function rawQuery(url) {
  const text = String(url ?? '');
  const at = text.indexOf('?');
  if (at < 0) return '';
  return text.slice(at + 1).replace(ENCODED, (character) => `%${character.charCodeAt(0).toString(16).toUpperCase().padStart(2, '0')}`);
}
