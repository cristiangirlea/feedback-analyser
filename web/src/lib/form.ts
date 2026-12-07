// A form body read strictly: a percent sign that starts no byte, or bytes that are not UTF-8,
// make the whole body unreadable instead of being replaced by a stand-in character.
function decode(part: string): string | null {
  try {
    return decodeURIComponent(part.replace(/\+/g, ' '));
  } catch {
    return null;
  }
}

export function parseForm(text: string): Record<string, string> | null {
  const values: Record<string, string> = {};
  for (const pair of text.split('&')) {
    if (pair === '') continue;
    const at = pair.indexOf('=');
    const name = decode(at === -1 ? pair : pair.slice(0, at));
    const value = decode(at === -1 ? '' : pair.slice(at + 1));
    if (name === null || value === null) return null;
    // The first value of a name is the one used, as a form sends each of ours once.
    if (!Object.hasOwn(values, name)) values[name] = value;
  }
  return values;
}
