import Link from 'next/link';
import { Alert, BUTTON, FIELD, Info, LINK } from '@/components/Notice';
import { Count, Destination, HEADING, MISSING, NAME, SegmentRows, Version, open } from '@/components/Theme';
import { NO_SUCH, type Caller } from '@/lib/imports';
import { formProblem } from '@/lib/messages';
import { first, idOf, pageCaller, unavailableText, type Params } from '@/lib/page';
import { PROBLEMS } from '@/lib/theme-edits';
import type { Detail } from '@/lib/theme-shapes';
import { listSegments, readTheme, targets } from '@/lib/themes';

const NOTICES: Record<string, string> = {
  accept: 'The theme is now active.',
  archive: 'The theme was archived.',
  rename: 'The name was saved.',
  merge: 'The themes were merged.',
  split: 'The selected groups now have themes of their own.',
  move: 'The selected segments were moved.',
};

async function Suggestions({ caller, theme, edit }: { caller: Caller; theme: Detail; edit: boolean }) {
  if (!theme.suggestions.length) return null;
  return (
    <>
      <h2 className={HEADING}>Suggestions</h2>
      <ul className="mt-2 space-y-2">
        {await Promise.all(theme.suggestions.map(async (item) => {
          const other = item.kind === 'merge' && theme.suggestions.length <= 5 ? await readTheme(caller, item.other) : null;
          if (other && other.kind !== 'ok') return <li key={item.id}><Alert>{unavailableText(other, MISSING)}</Alert></li>;
          const label = other
            ? <>{edit ? 'Merge into' : 'Suggested merge with'} <bdi>{other.value.name}</bdi></>
            : item.kind === 'merge' ? `Suggested merge with theme ${item.other}` : edit ? 'Split this theme' : 'Suggested split';
          const href = `/themes/${theme.id}/${item.kind}?suggestion_id=${item.id}&version=${theme.version}`;
          return <li key={item.id} className={NAME}>{edit ? <Link href={href} prefetch={false} className={LINK}>{label}</Link> : label}</li>;
        }))}
      </ul>
    </>
  );
}

function Actions({ theme, error }: { theme: Detail; error: string | null }) {
  const path = `/themes/${theme.id}`;
  return (
    <>
      <h2 className={HEADING}>Edit this theme</h2>
      <div className="mt-2 flex flex-wrap items-center gap-4">
        {theme.status === 'proposed' ? (
          <form method="post" action={`/actions${path}/accept`}>
            <Version theme={theme} />
            <button type="submit" className={BUTTON}>Accept theme</button>
          </form>
        ) : null}
        {(['merge', 'split', 'archive'] as const).map((action) => (
          <Link key={action} href={`${path}/${action}?version=${theme.version}`} prefetch={false} className={LINK}>
            {action === 'merge' ? 'Merge themes' : action === 'split' ? 'Split theme' : 'Archive theme'}
          </Link>
        ))}
      </div>
      <form method="post" action={`/actions${path}/rename`} className="mt-4 max-w-md">
        <Version theme={theme} />
        <label htmlFor="name">Theme name</label>
        <input id="name" name="name" required defaultValue={theme.name} className={FIELD} autoFocus={!!error}
          aria-invalid={!!error || undefined} aria-describedby={error ? 'name-error' : undefined} />
        {error ? <p id="name-error" role="alert" className="mt-1 text-sm text-red-800">{error}</p> : null}
        <button type="submit" className={`${BUTTON} mt-2`}>Rename theme</button>
      </form>
    </>
  );
}

async function Members({ caller, theme, edit, query }: { caller: Caller; theme: Detail; edit: boolean; query: Params }) {
  const cursor = first(query.cursor);
  const error = query.error === 'move_selection';
  const list = await listSegments(caller, theme.id, cursor);
  if (list.kind !== 'ok') return <Alert>{unavailableText(list, MISSING)}</Alert>;
  const { rows, next, total } = list.value;
  const choices = edit && rows.length ? await targets(caller, theme.id, first(query.active), first(query.proposed)) : null;
  const address = `/themes/${theme.id}?version=${theme.version}${cursor ? '&cursor=' + encodeURIComponent(cursor) : ''}`;
  const move = choices?.kind === 'ok' && choices.value.length > 0;
  return (
    <>
      <h2 id="segments" className={HEADING}>Segments</h2>
      <p className="text-sm"><Link href={`/themes/${theme.id}#segments`} className={LINK} prefetch={false}>{total} in this theme</Link></p>
      {choices && choices.kind !== 'ok' ? <Alert>{unavailableText(choices, MISSING)}</Alert> : null}
      {move ? (
        <form method="post" action={`/actions/themes/${theme.id}/move`} className="space-y-3">
          <Version theme={theme} />
          {(['cursor', 'active', 'proposed'] as const).map((field) => first(query[field]) ? (
            <input key={field} type="hidden" name={field} value={first(query[field])} />
          ) : null)}
          <fieldset>
            <legend>Tick the segments on this page to move.</legend>
            {error ? <p id="move-error" role="alert" className="text-red-800">Choose at least one segment to move.</p> : null}
            <SegmentRows caller={caller} rows={rows} move error={error} />
          </fieldset>
          <Destination choices={choices.value} next={choices.next} address={address} />
          <button type="submit" className={BUTTON}>Move selected segments</button>
        </form>
      ) : <SegmentRows caller={caller} rows={rows} />}
      {next ? <Link href={`/themes/${theme.id}?cursor=${encodeURIComponent(next)}#segments`} prefetch={false} rel="next" className={LINK}>Next segments</Link> : null}
    </>
  );
}

export default async function ThemePage({ params, searchParams }: { params: Promise<{ theme: string }>; searchParams: Promise<Params> }) {
  const page = await pageCaller();
  if (!page) return null;
  const id = idOf((await params).theme);
  const query = await searchParams;
  const result = id ? await readTheme(page.caller, id) : NO_SUCH;
  const code = first(query.error);
  const problem = formProblem(PROBLEMS, code, first(query.wait));
  const notice = first(query.notice);
  const back = <Link href="/themes" prefetch={false} className={LINK}>All themes</Link>;
  if (result.kind !== 'ok') {
    return <>{back}<h1 className="text-2xl font-semibold">Theme</h1><Alert>{unavailableText(result, MISSING)}</Alert></>;
  }
  const theme = result.value;
  const stale = query.version !== undefined && first(query.version) !== String(theme.version);
  const edit = page.canEdit && open(theme) && !stale;
  const field = edit && (code === 'invalid_name' || code === 'masking_failed');
  const destination = theme.mergedInto ? await readTheme(page.caller, theme.mergedInto) : null;

  return (
    <>
      {back}
      <h1 className={`mt-2 text-2xl font-semibold ${NAME}`}><bdi>{theme.name}</bdi></h1>
      {stale ? <Alert>{PROBLEMS.stale_theme}</Alert> : null}
      {problem && !field ? <Alert>{problem}</Alert> : null}
      {notice && Object.hasOwn(NOTICES, notice) ? <Info>{NOTICES[notice]}</Info> : null}
      <p className="mt-2 capitalize">{theme.status}</p>
      <p className="text-sm">Named by {theme.namedBy === 'person' ? 'a person' : 'the model'} | <Count theme={theme} /></p>
      {theme.status === 'archived' ? <p>This theme is archived. Its segments stay here.</p> : null}
      {theme.status === 'merged' ? (
        <p>This theme was merged{destination?.kind === 'ok' ? <> into <Link href={`/themes/${destination.value.id}`} className={LINK} prefetch={false}><bdi>{destination.value.name}</bdi></Link></> : null}.</p>
      ) : null}
      {destination && destination.kind !== 'ok' ? <Alert>{unavailableText(destination, MISSING)}</Alert> : null}
      {theme.description ? <p className={`mt-4 ${NAME}`}><bdi>{theme.description}</bdi></p> : null}
      <p className={`mt-2 ${NAME}`}>Keywords: <bdi>{theme.keywords.join(', ') || 'None'}</bdi></p>
      {theme.exemplars.length ? (
        <>
          <h2 className={HEADING}>Examples</h2>
          <SegmentRows caller={page.caller} rows={theme.exemplars} examples />
        </>
      ) : null}
      <Suggestions caller={page.caller} theme={theme} edit={edit} />
      {edit ? <Actions theme={theme} error={field ? problem : null} /> : null}
      <Members caller={page.caller} theme={theme} edit={edit} query={query} />
    </>
  );
}
