import { maskedText, passageBounds, pieces, type Range, type Span } from '@/lib/masked';

// Masked text with each masked part shown as its label, from the spans the API gave.
export function MaskedText({ text, spans, ranges }: { text: string; spans: Span[]; ranges?: Range[] }) {
  const parts = pieces(text, spans, ranges);
  return (
    <span data-testid="masked-text" className="whitespace-pre-wrap">
      {parts.map((piece, index) => {
        const part = piece.kind === 'text' ? (
          <span>{piece.text}</span>
        ) : (
          <span
            data-testid="masked-label"
            data-labels={piece.labels.join(' ')}
            title="A masked part; the original is not kept"
            className="rounded bg-slate-200 px-1 font-mono text-sm text-slate-900"
          >
            {maskedText(piece.labels)}
          </span>
        );
        const { begins, ends } = passageBounds(parts, index);
        return piece.marked ? (
          <mark key={index} className="bg-amber-100 text-slate-950 underline decoration-amber-700 underline-offset-4">
            {begins && <span className="sr-only">Theme passage begins. </span>}
            {part}
            {ends && <span className="sr-only"> Theme passage ends.</span>}
          </mark>
        ) : <span key={index}>{part}</span>;
      })}
    </span>
  );
}
