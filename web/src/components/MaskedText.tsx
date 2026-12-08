import { maskedText, pieces, type Span } from '@/lib/masked';

// Masked text with each masked part shown as its label, from the spans the API gave.
export function MaskedText({ text, spans }: { text: string; spans: Span[] }) {
  return (
    <span data-testid="masked-text" className="whitespace-pre-wrap">
      {pieces(text, spans).map((piece, index) =>
        piece.kind === 'text' ? (
          <span key={index}>{piece.text}</span>
        ) : (
          <span
            key={index}
            data-testid="masked-label"
            data-labels={piece.labels.join(' ')}
            title="A masked part; the original is not kept"
            className="rounded bg-slate-200 px-1 font-mono text-sm text-slate-900"
          >
            {maskedText(piece.labels)}
          </span>
        ),
      )}
    </span>
  );
}
