import Link from 'next/link';
import { Alert, BUTTON, FIELD, Info, LINK } from '@/components/Notice';
import { Count, Destination, HEADING, MISSING, NAME, SegmentRows, Version, open } from '@/components/Theme';
import { Start } from '@/components/Investigation';
import { readAlerts } from '@/lib/investigations';
import { NO_SUCH, type Caller } from '@/lib/imports';
import { formProblem } from '@/lib/messages';
import { first, idOf, pageCaller, unavailableText, type Params } from '@/lib/page';
import { PROBLEMS, formId, hasDestinations } from '@/lib/theme-edits';
import type { Detail } from '@/lib/theme-shapes';
import { listSegments, readTheme, targets } from '@/lib/themes';

const NOTICES: Record<string, string> = {
  archive: 'The theme was archived.',
  rename: 'The name was saved.',
  merge: 'The themes were merged.',
  split: 'The selected groups now have themes of their own.',
  move: 'The selected segments were moved.',
};

async function Investigate({ caller, theme, edit }: { caller: Caller; theme: Detail; edit: boolean }) {
  const alerts = await readAlerts(caller, theme.id);
  return (
    <section className="space-y-3">
      {edit ? <Start theme={theme.id} /> : null}
      {alerts.kind !== 'ok' ? <Alert>{unavailableText(alerts, MISSING)}</Alert> : alerts.value.length ? (
        <>
          <h2 className={HEADING}>Alerts</h2>
          <ul className="space-y-2">
            {alerts.value.map((alert) => (
              <li key={alert.id} id={`alert-${alert.week}`}>
                {edit ? <Start theme={theme.id} alert={alert} /> : `Week of ${alert.week}`}
              </li>
            ))}
          </ul>
        </>
      ) : null}
    </section>
  );
}

function Suggestions({ theme, edit }: { theme: Detail; edit: boolean }) {
  if (!theme.suggestions.length) return null;
  return (
    <>
      <h2 className={HEADING}>Suggestions</h2>
      <ul className="mt-2 space-y-2">
        {theme.suggestions.map((item) => {
          const label = item.kind === 'merge'
            ? <>{edit ? 'Merge into' : 'Suggested merge with'} <bdi>{item.other.name}</bdi></>
            : edit ? 'Split this theme' : 'Suggested split';
          const href = `/themes/${theme.id}/${item.kind}?suggestion_id=${item.id}&version=${theme.version}`;
          return <li key={item.id} className={NAME}>{edit ? <Link href={href} prefetch={false} className={LINK}>{label}</Link> : label}
            {item.kind === 'merge' ? <> (<Count theme={item.other} />)</> : null}
          </li>;
        })}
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
        <input id="name" name="name" required defaultValue={error ? '' : theme.name} className={FIELD} autoFocus={!!error}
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
  const size = formId(first(query.per_page)) ?? undefined;
  const list = await listSegments(caller, theme.id, cursor, size);
  if (list.kind !== 'ok') return <Alert>{unavailableText(list, MISSING)}</Alert>;
  const { rows, next, total } = list.value;
  const choices = edit && rows.length ? await targets(caller, theme.id, first(query.active), first(query.proposed)) : null;
  const pageSize = size ? '&per_page=' + size : '';
  const address = `/themes/${theme.id}?version=${theme.version}${cursor ? '&cursor=' + encodeURIComponent(cursor) : ''}${pageSize}`;
  const move = choices?.kind === 'ok' && hasDestinations(choices.value, choices.next);
  return (
    <>
      <h2 id="segments" className={HEADING}>Segments</h2>
      {query.notice === 'move' ? <Info>{NOTICES.move}</Info> : null}
      <p className="text-sm"><Link href={`/themes/${theme.id}#segments`} className={LINK} prefetch={false}>{total} in this theme</Link></p>
      {choices && choices.kind !== 'ok' ? <Alert>{unavailableText(choices, MISSING)}</Alert> : null}
      {cursor && !rows.length ? (
        <p>No more segments on this page. <Link href={`/themes/${theme.id}?version=${theme.version}${pageSize}#segments`} prefetch={false} className={LINK}>First page of segments</Link></p>
      ) : move ? (
        <form method="post" action={`/actions/themes/${theme.id}/move`} className="space-y-3">
          <Version theme={theme} />
          {size ? <input type="hidden" name="per_page" value={size} /> : null}
          {(['cursor', 'active', 'proposed'] as const).map((field) => first(query[field]) ? (
            <input key={field} type="hidden" name={field} value={first(query[field])} />
          ) : null)}
          <fieldset>
            <legend>Tick the segments on this page to move.</legend>
            {error ? <p id="move-error" role="alert" className="text-red-800">Choose at least one segment to move.</p> : null}
            <SegmentRows rows={rows} move error={error} />
          </fieldset>
          <Destination choices={choices.value} next={choices.next} address={address} />
          <button type="submit" className={BUTTON}>Move selected segments</button>
        </form>
      ) : <SegmentRows rows={rows} />}
      {next ? <Link href={`/themes/${theme.id}?cursor=${encodeURIComponent(next)}${pageSize}#segments`} prefetch={false} rel="next" className={LINK}>Next segments</Link> : null}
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
  const problem = formProblem({
    ...PROBLEMS,
    investigation_in_progress: 'An investigation is already running for this theme.',
    invalid_alert: 'This alert is no longer available.',
  }, code, first(query.wait));
  const notice = first(query.notice);
  const back = <Link href="/themes/list" prefetch={false} className={LINK}>All themes</Link>;
  if (result.kind !== 'ok') {
    return <>{back}<h1 className="text-2xl font-semibold">Theme</h1><Alert>{unavailableText(result, MISSING)}</Alert></>;
  }
  const theme = result.value;
  const stale = query.version !== undefined && first(query.version) !== String(theme.version);
  const edit = page.canEdit && open(theme) && !stale;
  const field = edit && problem && (query.rename === '1' || code === 'invalid_name' || code === 'masking_failed');
  const destination = theme.mergedInto ? await readTheme(page.caller, theme.mergedInto) : null;

  return (
    <>
      {back}
      <h1 className={`mt-2 text-2xl font-semibold ${NAME}`}><bdi>{theme.name}</bdi></h1>
      {stale ? <Alert>{PROBLEMS.stale_theme} <Link href={`/themes/${theme.id}`} className={LINK} prefetch={false}>Open current theme</Link></Alert> : null}
      {problem && !field ? <Alert>{problem} {code === 'investigation_in_progress' ? (
        <Link href="/investigations" prefetch={false} className={LINK}>Open the queue</Link>
      ) : null}</Alert> : null}
      {notice && notice !== 'move' && Object.hasOwn(NOTICES, notice) ? <Info>{NOTICES[notice]} {notice === 'split' && theme.count === 0 ? 'This theme is now empty.' : null}</Info> : null}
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
          <SegmentRows rows={theme.exemplars} />
        </>
      ) : null}
      {open(theme) ? <Investigate caller={page.caller} theme={theme} edit={edit} /> : null}
      <Suggestions theme={theme} edit={edit} />
      {edit ? <Actions theme={theme} error={field ? problem + (code === 'masking_failed' ? '' : ' Enter the name again.') : null} /> : null}
      <Members caller={page.caller} theme={theme} edit={edit} query={query} />
    </>
  );
}
