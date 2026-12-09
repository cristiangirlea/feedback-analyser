// A masked text cut into what is shown as it is and what is shown as a label. The places come from
// the API's spans, in Unicode code points with the end excluded; nothing is read from the text
// itself to find a masked part, and the masked characters are never shown.
export type Span = { start: number; end: number; label: string };
export type Piece = { kind: 'text'; text: string } | { kind: 'masked'; labels: string[] };

const LABEL = /^[A-Z][A-Z0-9_]{0,31}$/;

// A label is shown only when it looks like one; anything else is shown as a generic mark.
export function labelText(label: string): string {
  return LABEL.test(label) ? label : 'MASKED';
}

export function pieces(text: string, spans: readonly Span[]): Piece[] {
  // Code points, not UTF-16 units: an emoji or a letter outside the basic plane counts once.
  const points = Array.from(text);
  const usable = spans
    .map((span) => ({ start: Math.max(0, span.start), end: Math.min(points.length, span.end), label: labelText(span.label) }))
    .filter((span) => Number.isSafeInteger(span.start) && Number.isSafeInteger(span.end) && span.start < span.end)
    .sort((a, b) => a.start - b.start || a.end - b.end);

  // Overlapping spans become one masked part with each of their labels; touching ones stay apart.
  const merged: { start: number; end: number; labels: string[] }[] = [];
  for (const span of usable) {
    const last = merged[merged.length - 1];
    if (last && span.start < last.end) {
      last.end = Math.max(last.end, span.end);
      if (!last.labels.includes(span.label)) last.labels.push(span.label);
    } else {
      merged.push({ start: span.start, end: span.end, labels: [span.label] });
    }
  }

  const result: Piece[] = [];
  let at = 0;
  for (const part of merged) {
    if (part.start > at) result.push({ kind: 'text', text: points.slice(at, part.start).join('') });
    result.push({ kind: 'masked', labels: part.labels });
    at = part.end;
  }
  if (at < points.length) result.push({ kind: 'text', text: points.slice(at).join('') });
  return result;
}

// How a masked part reads: one label in brackets, or several joined.
export function maskedText(labels: readonly string[]): string {
  return `[${labels.join('/')}]`;
}
