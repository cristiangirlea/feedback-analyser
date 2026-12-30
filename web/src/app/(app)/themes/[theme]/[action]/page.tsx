import Link from 'next/link';
import { Alert, BUTTON, FIELD, LINK } from '@/components/Notice';
import { Count, Destination, HEADING, MISSING, NAME, SegmentRows, Version, open } from '@/components/Theme';
import { LIST_PAGES, type Caller } from '@/lib/imports';
import { FORBIDDEN_TEXT } from '@/lib/messages';
import { first, idOf, pageCaller, unavailableText, type Params } from '@/lib/page';
import { PROBLEMS, destination, formId, groupCount } from '@/lib/theme-edits';
import type { Detail, Suggestion, Theme } from '@/lib/theme-shapes';
import { examples, listSegments, preview, readTheme, targets } from '@/lib/themes';

type Edit = { caller: Caller; theme: Detail; query: Params; suggestion?: Suggestion };

function Confirm({ label }: { label: string }) {
  return (
    <div className="mt-4 space-y-3">
      <label className="flex items-center gap-2">
        <input type="checkbox" name="confirm" value="yes" required /> Yes, {label.toLowerCase()}
      </label>
      <button type="submit" className={BUTTON}>{label}</button>
    </div>
  );
}

function Summary({ theme }: { theme: Theme }) {
  return <p className={`mt-2 ${NAME}`}><bdi>{theme.name}</bdi> (<Count theme={theme} />)</p>;
}

async function Merge({ caller, theme, query, suggestion }: Edit) {
  const suggested = suggestion?.kind === 'merge' ? suggestion.other : undefined;
  const into = destination(first(query.into));
  if (query.into && !into) return <Alert>{PROBLEMS.invalid_id}</Alert>;
  if (into) {
    const target = await readTheme(caller, into.into);
    if (target.kind !== 'ok') return <Alert>{unavailableText(target, MISSING)}</Alert>;
    const other = target.value;
    if (other.id === theme.id) return <Alert>{PROBLEMS.same_theme}</Alert>;
    if (other.version !== into.into_version) return <Alert>{PROBLEMS.stale_theme}</Alert>;
    if (!open(other)) return <Alert>{PROBLEMS.theme_closed}</Alert>;
    return (
      <form method="post" action={`/actions/themes/${theme.id}/merge`}>
        <Version theme={theme} suggestion={suggested === other.id ? suggestion?.id : undefined} />
        <input type="hidden" name="into" value={`${other.id}:${other.version}`} />
        <h2 className={HEADING}>Merge</h2>
        <Summary theme={theme} />
        <h2 className={HEADING}>Into</h2>
        <Summary theme={other} />
        <p className="mt-4">All the segments of the first theme will move into the second. The second keeps its name and the first will be marked as merged.</p>
        <Confirm label="Merge themes" />
      </form>
    );
  }
  const choices = await targets(caller, theme.id, first(query.active), first(query.proposed));
  if (choices.kind !== 'ok') return <Alert>{unavailableText(choices, MISSING)}</Alert>;
  if (suggested && !choices.value.some((item) => item.id === suggested)) {
    const target = await readTheme(caller, suggested);
    if (target.kind !== 'ok') return <Alert>{unavailableText(target, MISSING)}</Alert>;
    choices.value.unshift(target.value);
  }
  if (!choices.value.length) return <p>There is no other open theme to merge into.</p>;
  return (
    <form method="get" action={`/themes/${theme.id}/merge`} className="mt-4 space-y-3">
      <Version theme={theme} suggestion={suggestion?.id} />
      <Destination choices={choices.value} selected={suggested} next={choices.next}
        address={`/themes/${theme.id}/merge?version=${theme.version}${suggestion ? '&suggestion_id=' + suggestion.id : ''}`} />
      <button type="submit" className={BUTTON}>Review merge</button>
    </form>
  );
}

async function GroupMembers({ caller, theme, ids, address, cursor }: {
  caller: Caller; theme: Detail; ids: number[]; address: string; cursor?: string;
}) {
  const members = new Set(ids);
  const last = ids.reduce((max, id) => Math.max(max, id), 0);
  let list = await listSegments(caller, theme.id, cursor);
  for (let page = 1; page < LIST_PAGES && list.kind === 'ok' && list.value.next && !list.value.rows.some((row) => members.has(row.id)); page++) {
    list = await listSegments(caller, theme.id, list.value.next);
  }
  if (list.kind !== 'ok') return <Alert>{unavailableText(list, MISSING)}</Alert>;
  const rows = list.value.rows.filter((row) => members.has(row.id));
  const pending = ids.filter((id) => id > (list.value.rows.at(-1)?.id ?? 0));
  return (
    <>
      <h2 className={HEADING}>Segments in this group</h2>
      <Link href={address} className={LINK} prefetch={false}>{ids.length} {ids.length === 1 ? 'segment' : 'segments'}</Link>
      {rows.length ? <SegmentRows caller={caller} rows={rows} /> : (
        <>
          <p>Continue to read the text of these segments.</p>
          <ul>{pending.map((id) => <li key={id} data-segment={id}>Segment {id}</li>)}</ul>
        </>
      )}
      {list.value.next && (list.value.rows.at(-1)?.id ?? 0) < last ? (
        <Link href={`${address}&cursor=${encodeURIComponent(list.value.next)}`} prefetch={false} className={LINK}>Next segments</Link>
      ) : null}
    </>
  );
}

async function Split({ caller, theme, query, suggestion }: Edit) {
  const parts = suggestion?.kind === 'split' ? suggestion.parts : null;
  const count = groupCount(first(query.groups) ?? String(Math.max(2, Math.min(5, parts?.length ?? 2))));
  if (!count) return <Alert>{PROBLEMS.invalid_groups}</Alert>;
  const result = await preview(caller, theme.id, count);
  if (result.kind === 'error') return <Alert>{PROBLEMS[result.code]}</Alert>;
  if (result.kind === 'unauthorised') return <Alert>{unavailableText({ kind: 'expired' }, MISSING)}</Alert>;
  if (result.kind !== 'ok') return <Alert>{unavailableText(result, MISSING)}</Alert>;
  const { groups, version } = result.value;
  if (version !== theme.version) return <Alert>{PROBLEMS.stale_theme}</Alert>;
  const address = `/themes/${theme.id}/split?version=${version}&groups=${count}`;
  if (query.group) {
    const index = formId(first(query.group));
    if (!index || !groups[index - 1]) return <Alert>{PROBLEMS.invalid_groups}</Alert>;
    return <GroupMembers caller={caller} theme={theme} ids={groups[index - 1]} address={`${address}&group=${index}`} cursor={first(query.cursor)} />;
  }
  const samples = await examples(caller, theme.id, groups.flatMap((group) => group.slice(0, 3)));
  if (samples.kind !== 'ok') return <Alert>{unavailableText(samples, MISSING)}</Alert>;
  const proposed = parts?.map((ids) => new Set(ids));
  const matches = groups.map((group) => proposed?.some((part) => part.size === group.length && group.every((id) => part.has(id))));
  const error = query.error === 'split_selection';
  const different = proposed && (proposed.length !== groups.length || matches.some((match) => !match));

  return (
    <>
      <form method="get" action={`/themes/${theme.id}/split`} className="mt-4 flex flex-wrap items-end gap-3">
        <Version theme={theme} suggestion={suggestion?.id} />
        <label>
          Number of groups
          <select name="groups" defaultValue={count} className={FIELD}>
            {[2, 3, 4, 5].map((n) => <option key={n}>{n}</option>)}
          </select>
        </label>
        <button type="submit" className={BUTTON}>Show groups</button>
      </form>
      {different ? <Alert>The suggested groups differ from the groups available now. Check the examples and choose which groups to split off.</Alert> : null}
      {!groups.length ? <p className="mt-4">There are no groups to split off yet.</p> : (
        <form method="post" action={`/actions/themes/${theme.id}/split`}>
          <Version theme={theme} suggestion={suggestion?.id} />
          <input type="hidden" name="groups" value={count} />
          <h2 className={HEADING}>Groups to split off</h2>
          {error ? <p id="split-error" role="alert" className="text-red-800">Choose at least one group to split off.</p> : null}
          <p>Each ticked group will become a new active theme. The other segments will stay here.</p>
          {groups.map((group, index) => (
            <section key={group[0]} data-group={index} className="mt-4">
              <h3 className="font-medium">
                <label className="flex items-center gap-2">
                  <input type="checkbox" name={`group${index}`} value="yes" defaultChecked={!error && !different && matches[index]}
                    autoFocus={error && index === 0} aria-invalid={error || undefined} aria-describedby={error ? 'split-error' : undefined} />
                  Group {index + 1}
                </label>
                <Link href={`${address}&group=${index + 1}`} prefetch={false} className={LINK}>
                  {group.length} {group.length === 1 ? 'segment' : 'segments'}
                </Link>
              </h3>
              {group.some((id) => samples.value.has(id)) ? <SegmentRows caller={caller} rows={group.slice(0, 3).flatMap((id) => {
                const sample = samples.value.get(id);
                return sample ? [sample] : [];
              })} examples /> : <p>Open the segment count to read this group.</p>}
            </section>
          ))}
          <Confirm label="Split theme" />
        </form>
      )}
    </>
  );
}

export default async function EditPage({ params, searchParams }: { params: Promise<{ theme: string; action: string }>; searchParams: Promise<Params> }) {
  const page = await pageCaller();
  if (!page) return null;
  const route = await params;
  const id = idOf(route.theme);
  const action = route.action;
  const query = await searchParams;
  if (!id || !['archive', 'merge', 'split'].includes(action)) return <Alert>{MISSING}</Alert>;
  const result = await readTheme(page.caller, id);
  const title = action === 'archive' ? 'Archive theme?' : action === 'merge' ? 'Merge themes' : 'Split theme';
  const heading = <h1 className="mt-2 text-2xl font-semibold">{title}</h1>;
  const back = <Link href={`/themes/${id}`} className={LINK} prefetch={false}>Back to theme</Link>;
  if (result.kind !== 'ok') return <>{back}{heading}<Alert>{unavailableText(result, MISSING)}</Alert></>;
  const theme = result.value;
  const suggestion = theme.suggestions.find((item) => item.id === formId(first(query.suggestion_id)) && item.kind === action);

  return (
    <>
      {back}
      {heading}
      <Summary theme={theme} />
      {!page.canEdit ? <Alert>{FORBIDDEN_TEXT}</Alert>
        : query.version && formId(first(query.version)) !== theme.version ? <Alert>{PROBLEMS.stale_theme}</Alert>
        : !open(theme) ? <Alert>{PROBLEMS.theme_closed}</Alert>
        : query.suggestion_id && !suggestion ? <Alert>{PROBLEMS.missing}</Alert>
        : action === 'merge' ? <Merge caller={page.caller} theme={theme} query={query} suggestion={suggestion} />
        : action === 'split' ? <Split caller={page.caller} theme={theme} query={query} suggestion={suggestion} />
        : (
          <form method="post" action={`/actions/themes/${id}/archive`}>
            <Version theme={theme} />
            <p className="mt-4">The segments will stay in this theme. It will be closed to new members and edits.</p>
            <Confirm label="Archive theme" />
          </form>
        )}
    </>
  );
}
