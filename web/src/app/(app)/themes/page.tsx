import Link from 'next/link';
import { headers } from 'next/headers';
import { Start } from '@/components/Investigation';
import { Alert, BUTTON, FIELD, Info, LINK } from '@/components/Notice';
import { negativeShare, readBoard, trendText, type Counts, type Row } from '@/lib/board';
import { commentsAddress, filterQuery, isFiltered, NO_FILTER, type CommentFilter } from '@/lib/comment-shapes';
import { sourcePage } from '@/lib/imports';
import { PROBLEMS } from '@/lib/theme-edits';
import { formProblem, OTHER_WORKSPACE_TEXT } from '@/lib/messages';
import { first, pageCaller, unavailableText, type Params } from '@/lib/page';
import { REQUEST_QUERY_HEADER, workspaceOf } from '@/lib/request-query';
import { formOf, sentForm } from '@/lib/sent-filter';

function BoardRow({ row, counts, workspace, filter, canEdit }: {
  canEdit?: boolean;
  row?: Row;
  counts: Counts;
  workspace: number;
  filter: CommentFilter;
}) {
  const name = row?.name ?? 'Unassigned';
  const theme = row?.id ?? 'none';
  const address = (themeSentiment?: 'negative' | 'mixed') => commentsAddress(workspace, { ...filter, theme, themeSentiment });
  const negative = `${negativeShare(counts)} (${counts.negative})`;
  const cell = 'px-2 py-3 text-right tabular-nums';
  return (
    <tr className="border-b border-slate-300">
      <th scope="row" className="w-40 max-w-40 px-2 py-3 text-left font-medium break-words">
        {row ? <Link href={`/themes/${row.id}`} prefetch={false} className={LINK}><bdi>{name}</bdi></Link> : name}
      </th>
      <td className={cell}>
        <Link href={address()} prefetch={false} className={LINK} aria-label={`${counts.mentions} mentions of ${name}`}>{counts.mentions}</Link>
      </td>
      <td className={cell}>
        <Link href={address('negative')} prefetch={false} className={LINK} aria-label={`${negative} negative mentions of ${name}`}>
          {negative}
        </Link>
      </td>
      <td className={cell}>
        <Link href={address('mixed')} prefetch={false} className={LINK} aria-label={`${counts.mixed} mixed mentions of ${name}`}>{counts.mixed}</Link>
      </td>
      <td className="px-2 py-3">
        {row ? trendText(row.ratio) : '–'}
        {row?.week ? <time className="block text-xs text-slate-600" dateTime={row.week}>{row.week}</time> : null}
      </td>
      <td className="px-2 py-3">
        {row?.alert && row.week ? (
          <>
            <Link href={`/themes/${row.id}#alert-${row.week}`} prefetch={false} className={`${LINK} font-bold text-red-800`}>! Alert</Link>
            {canEdit ? <Start theme={row.id} alert={{ week: row.week }} /> : null}
          </>
        ) : '–'}
      </td>
    </tr>
  );
}

export default async function ThemesPage({ searchParams }: { searchParams: Promise<Params> }) {
  const page = await pageCaller();
  if (!page) return null;
  const query = (await headers()).get(REQUEST_QUERY_HEADER) ?? '';
  const workspace = page.caller.workspaceId;
  const given = workspaceOf(query);
  const heading = <h1 className="text-2xl font-semibold">Themes</h1>;
  if (given.kind === 'unreadable' || (given.kind === 'id' && given.id !== workspace)) {
    return <>{heading}<Alert>{OTHER_WORKSPACE_TEXT}</Alert><Link href="/themes" className={LINK}>Themes in this workspace</Link></>;
  }
  const params = await searchParams;
  const problem = formProblem(PROBLEMS, first(params.error), first(params.wait));
  const sourceCursor = first(params.sources);
  const [result, sources] = await Promise.all([readBoard(page.caller, query), sourcePage(page.caller, sourceCursor)]);
  const board = result.kind === 'ok' ? result.value : null;
  const filter = board?.filter ?? NO_FILTER;
  const form = result.kind === 'invalid' ? sentForm(query) : formOf(filter);
  if (result.kind === 'invalid') {
    for (const { field } of result.errors) {
      if (field === 'import' || field === 'rating' || field === 'language') form[field] = '';
      if (field === 'label') form.labels = [];
    }
  }
  const choices = sources.kind === 'ok' ? sources.value.items : [];
  const proposed = board?.themes.filter((row) => row.status === 'proposed') ?? [];
  const active = board?.themes.filter((row) => row.status === 'active') ?? [];
  const hidden = new URLSearchParams();
  for (const field of ['import', 'rating', 'language'] as const) {
    if (form[field]) hidden.set(field, form[field]);
  }
  form.labels.forEach(([name, value], n) => {
    hidden.set(`label[${n}][name]`, name);
    hidden.set(`label[${n}][value]`, value);
  });
  const sourcesAddress = new URLSearchParams(hidden);
  sourcesAddress.set('workspace', String(workspace));
  for (const field of ['from', 'to', 'source'] as const) {
    if (form[field]) sourcesAddress.set(field, form[field]);
  }
  const address = (cursor: string | null) => `/themes?workspace=${workspace}&${filterQuery(filter, cursor)}`;

  return (
    <>
      <div className="flex flex-wrap items-baseline justify-between gap-3">
        {heading}
        <Link href={`/themes/list?workspace=${workspace}`} prefetch={false} className={LINK}>Archived and merged themes</Link>
      </div>
      {problem ? <Alert>{problem}</Alert> : null}
      {params.notice === 'accept' ? <Info>The theme is now active.</Info> : null}
      <form method="get" action="/themes" className="mt-4 grid gap-3 sm:grid-cols-4" aria-label="Filter themes">
        <input type="hidden" name="workspace" value={workspace} />
        {Array.from(hidden, ([name, value]) => (
          <input key={name} type="hidden" name={name} value={value} />
        ))}
        <label>From<input type="date" name="from" defaultValue={form.from} className={FIELD} /></label>
        <label>To<input type="date" name="to" defaultValue={form.to} className={FIELD} /></label>
        <label className="min-w-0">Source
          <select name="source" defaultValue={form.source} className={FIELD}>
            <option value="">Every source</option>
            {choices.map((source) => <option key={source.id} value={source.id}>{source.name}</option>)}
            {form.source && !choices.some(({ id }) => String(id) === form.source) ? <option value={form.source}>Source {form.source}</option> : null}
          </select>
        </label>
        <button type="submit" className={`${BUTTON} self-end`}>Show</button>
        <p className="text-sm text-slate-700 sm:col-span-4">Leave both dates blank for all comments, including those without a date.</p>
      </form>
      {form.import || form.rating || form.language || form.labels.length ? (
        <p className="text-sm break-words">
          {form.import ? `Import ${form.import}. ` : null}
          {form.rating ? `Rating ${form.rating}. ` : null}
          {form.language ? `Language ${form.language}. ` : null}
          {form.labels.map(([name, value]) => <bdi key={name}>{name} = {value}. </bdi>)}
          <Link href={`/themes?workspace=${workspace}`} prefetch={false} className={LINK}>Clear filters</Link>
        </p>
      ) : null}
      {sources.kind !== 'ok' ? <Alert>{unavailableText(sources, 'Sources unavailable.')}</Alert> : null}
      {sourceCursor ? <Link href={`/themes?${sourcesAddress}`} prefetch={false} className={LINK}>First sources</Link> : null}
      {sources.kind === 'ok' && sources.value.next ? (
        <Link href={`/themes?${sourcesAddress}&sources=${encodeURIComponent(sources.value.next)}`} prefetch={false} className={LINK}>More sources</Link>
      ) : null}
      {result.kind === 'invalid' ? <Alert>{result.errors.map(({ field, message }) => <span key={field} className="block">{message}</span>)}</Alert>
        : result.kind !== 'ok' ? <Alert>{unavailableText(result, 'The board is unavailable.')}</Alert> : null}
      {board ? (
        <>
          <p className="mt-6 text-lg font-semibold">
            <Link href={commentsAddress(workspace, filter)} prefetch={false} className={LINK}>{board.comments} {board.comments === 1 ? 'comment' : 'comments'}</Link>
          </p>
          {board.processing ? <Info>Feedback is being processed. Counts can still change.</Info> : null}
          <p className="mt-2 text-sm text-slate-700">Trends use the latest finished week and the four before it, regardless of the dates chosen.
            {isFiltered(filter) ? ' Alerts cover all comments in this workspace.' : null}
          </p>
          <div className="mt-4 overflow-x-auto" tabIndex={0} role="region" aria-label="Theme board">
            <table className="w-full min-w-[36rem] text-sm">
              <caption className="sr-only">Comments by theme and sentiment, with weekly trends and alerts</caption>
              <thead className="border-b-2 border-slate-400 text-left">
                <tr>
                  <th scope="col" className="p-2">Theme</th>
                  {['Mentions', 'Negative', 'Mixed'].map((title) => <th key={title} scope="col" className="p-2 text-right">{title}</th>)}
                  <th scope="col" className="p-2">Trend</th>
                  <th scope="col" className="p-2">Alert</th>
                </tr>
              </thead>
              {[{ title: 'New', rows: proposed }, { title: 'Active', rows: active }].map(({ title, rows }) => rows.length ? (
                <tbody key={title}>
                  <tr><th scope="rowgroup" colSpan={6} className="bg-slate-100 p-2 text-left">{title}</th></tr>
                  {rows.map((row) => <BoardRow key={row.id} row={row} canEdit={page.canEdit} counts={row} workspace={workspace} filter={filter} />)}
                </tbody>
              ) : null)}
              <tfoot><BoardRow counts={board.unassigned} workspace={workspace} filter={filter} /></tfoot>
            </table>
          </div>
          {board.next ? <Link href={address(board.next)} prefetch={false} rel="next" className={LINK}>Next themes</Link> : null}
        </>
      ) : null}
    </>
  );
}
