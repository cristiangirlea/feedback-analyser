// A masked text cut into what is shown as it is and what is shown as a label. The places come from
// the API's spans, in Unicode code points with the end excluded; nothing is read from the text
// itself to find a masked part, and the masked characters are never shown.
export type Span = { start: number; end: number; label: string };
export type Range = { start: number; end: number };
export type Piece = ({ kind: 'text'; text: string } | { kind: 'masked'; labels: string[] }) & { marked?: boolean };

const LABEL = /^[A-Z][A-Z0-9_]{0,31}$/;

// A label is shown only when it looks like one; anything else is shown as a generic mark.
export function labelText(label: string): string {
  return LABEL.test(label) ? label : 'MASKED';
}

export function pieces(text: string, spans: readonly Span[], ranges: readonly Range[] = []): Piece[] {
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
  // Cut only visible text so a mask crossed by a boundary stays a single readable label.
  const passages: Range[] = [];
  for (const range of [...ranges].sort((a, b) => a.start - b.start)) {
    const previous = passages.at(-1);
    if (previous && range.start < previous.end) previous.end = Math.max(previous.end, range.end);
    else passages.push({ ...range });
  }
  let index = 0;
  function next(at: number) {
    while (index < passages.length && passages[index].end <= at) index++;
    return passages[index];
  }
  function visible(start: number, end: number) {
    while (start < end) {
      const passage = next(start);
      const marked = passage && passage.start <= start;
      const stop = Math.min(end, marked ? passage.end : passage?.start ?? end);
      result.push({ kind: 'text', text: points.slice(start, stop).join(''), ...(marked ? { marked } : {}) });
      start = stop;
    }
  }
  let at = 0;
  for (const part of merged) {
    visible(at, part.start);
    const marked = (next(part.start)?.start ?? part.end) < part.end;
    result.push({ kind: 'masked', labels: part.labels, ...(marked ? { marked } : {}) });
    at = part.end;
  }
  visible(at, points.length);
  return result;
}

export function passageBounds(parts: Piece[], index: number) {
  return {
    begins: !parts[index - 1]?.marked,
    ends: !parts[index + 1]?.marked,
  };
}

// How a masked part reads: one label in brackets, or several joined.
export function maskedText(labels: readonly string[]): string {
  return `[${labels.join('/')}]`;
}
