import Link from 'next/link';
import { MaskedText } from '@/components/MaskedText';
import { Alert, FIELD, LINK } from '@/components/Notice';
import { unavailableText } from '@/lib/page';
import type { Caller } from '@/lib/imports';
import { displayText, type Segment, type Theme } from '@/lib/theme-shapes';
import { excerpts } from '@/lib/themes';

export const HEADING = 'mt-6 text-lg font-semibold';
export const NAME = 'break-words [overflow-wrap:anywhere]';
export const MISSING = 'This theme does not exist.';
export const open = (theme: Theme) => theme.status === 'active' || theme.status === 'proposed';

export function Count({ theme }: { theme: Theme }) {
  return (
    <Link href={`/themes/${theme.id}#segments`} prefetch={false} className={LINK}>
      {theme.count} {theme.count === 1 ? 'segment' : 'segments'}
    </Link>
  );
}

export function ThemeRow({ theme }: { theme: Theme }) {
  return (
    <li data-theme={theme.id} className="flex flex-wrap items-baseline justify-between gap-3 py-3">
      <Link href={`/themes/${theme.id}`} prefetch={false} className={`${LINK} ${NAME} font-medium`}>
        <bdi>{theme.name}</bdi>
      </Link>
      <span className="text-sm text-slate-700">
        Named by {theme.namedBy === 'person' ? 'a person' : 'the model'} | <Count theme={theme} />
      </span>
    </li>
  );
}

export function Version({ theme, suggestion }: { theme: Theme; suggestion?: number }) {
  return (
    <>
      <input type="hidden" name="version" value={theme.version} />
      {suggestion ? <input type="hidden" name="suggestion_id" value={suggestion} /> : null}
    </>
  );
}

export function Destination({ choices, selected, next, address }: {
  choices: Theme[]; selected?: number; next: { status: string; cursor: string }[]; address: string;
}) {
  const choice = choices.find((t) => t.id === selected);
  return (
    <>
      <label className="block max-w-md">
        Destination theme
        <select name="into" required defaultValue={choice ? `${choice.id}:${choice.version}` : ''} className={FIELD}>
          <option value="">Choose a theme</option>
          {choices.map((t) => (
            <option key={t.id} value={`${t.id}:${t.version}`}>{t.name} ({t.status}, theme {t.id})</option>
          ))}
        </select>
      </label>
      {next.map(({ status, cursor }) => (
        <Link key={status} href={`${address}&${status}=${encodeURIComponent(cursor)}`} prefetch={false} className={LINK}>
          More {status} destinations
        </Link>
      ))}
    </>
  );
}

export async function SegmentRows({ caller, rows, move = false, examples = false, error }: { caller: Caller; rows: Segment[]; move?: boolean; examples?: boolean; error?: boolean }) {
  const withSpans = examples || rows.length <= 5;
  const texts = await excerpts(caller, withSpans ? rows : []);
  if (texts.kind !== 'ok') return <Alert>{unavailableText(texts, 'A comment is no longer available.')}</Alert>;
  return (
    <ul className="mt-2 divide-y divide-slate-300 border-y border-slate-300">
      {rows.map((row, index) => {
        const part = texts.value.get(row.id);
        const text = <bdi className={NAME}>{part ? <MaskedText {...part} /> : withSpans ? 'Read the full comment' : displayText(row.text)}</bdi>;
        return (
          <li key={row.id} data-segment={row.id} className="py-3">
            {move ? (
              <label className="flex items-start gap-3">
                <input type="checkbox" name={`segment-${row.id}`} value="yes" className="mt-1"
                  autoFocus={error && index === 0} aria-invalid={error || undefined} aria-describedby={error ? 'move-error' : undefined} />
                {text}
              </label>
            ) : text}
            <Link href={`/comments/${row.commentId}`} prefetch={false} className={`${LINK} block text-sm`}>
              Open comment
            </Link>
          </li>
        );
      })}
    </ul>
  );
}
