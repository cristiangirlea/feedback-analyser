import { headers } from 'next/headers';
import { AskForm } from '@/components/AskForm';
import { Alert, LINK } from '@/components/Notice';
import { HEADING, NAME } from '@/components/Theme';
import { askProblem } from '@/lib/ask';
import { moment } from '@/lib/import-shapes';
import { listSources } from '@/lib/imports';
import { OTHER_WORKSPACE_TEXT, waitFrom } from '@/lib/messages';
import { first, idOf, pageCaller, unavailableText, type Params } from '@/lib/page';
import { readQuestions } from '@/lib/questions';
import { REQUEST_QUERY_HEADER } from '@/lib/request-query';
import { sentForm } from '@/lib/sent-filter';
import { readTheme } from '@/lib/themes';

export default async function AskPage({ searchParams }: { searchParams: Promise<Params> }) {
  const page = await pageCaller();
  if (!page) return null;
  const { caller, canEdit } = page;
  const workspace = caller.workspaceId;
  const query = await searchParams;
  const heading = <h1 className="text-2xl font-semibold">Ask</h1>;
  if (query.workspace !== undefined && query.workspace !== String(workspace)) {
    return <>{heading}<Alert>{OTHER_WORKSPACE_TEXT}</Alert><a href={`/ask?workspace=${workspace}`} className={LINK}>{canEdit ? 'Ask in this workspace' : 'Questions in this workspace'}</a></>;
  }
  const cursor = first(query.cursor);
  const form = sentForm((await headers()).get(REQUEST_QUERY_HEADER) ?? '');
  const themeId = idOf(form.theme ?? '');
  const [history, sources, theme] = await Promise.all([
    readQuestions(caller, cursor), canEdit ? listSources(caller) : null, canEdit && themeId ? readTheme(caller, themeId) : null,
  ]);
  const themeName = form.theme === 'none' ? 'Unassigned' : theme?.kind === 'ok' ? theme.value.name : undefined;
  const start = `/ask?workspace=${workspace}`;
  const problem = canEdit ? null : askProblem(first(query.error), waitFrom(first(query.wait)));
  const firstPage = <a href={`${start}#earlier`} className={LINK}>First page</a>;

  return (
    <div className={NAME}>
      {heading}
      {sources && sources.kind !== 'ok' ? <Alert>{unavailableText(sources, 'Sources are unavailable.')}</Alert> : null}
      {theme && theme.kind !== 'ok' ? <Alert>{unavailableText(theme, 'This theme is unavailable.')}</Alert> : null}
      {canEdit ? (
        <AskForm workspace={workspace} form={form} themeName={themeName} error={first(query.error)} wait={first(query.wait)}
          sources={sources?.kind === 'ok' ? sources.value.items.map(({ id, name }) => ({ id, name })) : []} />
      ) : (
        <>
          {problem ? <Alert>{problem.message}</Alert> : null}
          <p className="mt-2">An editor can ask questions. You can read the answers.</p>
        </>
      )}
      <h2 id="earlier" className={HEADING}>Earlier questions</h2>
      {history.kind !== 'ok' ? (
        <Alert>{history.kind === 'invalid' ? 'This page is unavailable. Start again from the first page.' :
          unavailableText(history, 'Questions are unavailable.')} {firstPage}</Alert>
      ) : (
        <>
          {!history.value.rows.length ? <p>{cursor ? 'There are no more questions.' : 'No questions yet.'}</p> : (
            <ol className="my-3 divide-y divide-slate-300 border-y border-slate-300">
              {history.value.rows.map((item) => (
                <li key={item.id} className="py-3">
                  <a href={`/ask/${item.id}`} className={LINK}><bdi>{item.masked_question}</bdi></a>
                  <p className="text-sm text-slate-700">
                    {item.outcome === 'answered' ? 'Answered' : 'No answer'} · {item.feedback ? `Rated ${item.feedback}` : 'Not rated'} · {moment(item.created_at) ?? 'No date'}
                  </p>
                </li>
              ))}
            </ol>
          )}
          <div className="flex flex-wrap gap-4">
            {cursor ? firstPage : null}
            {history.value.next ? (
              <a href={`${start}&cursor=${encodeURIComponent(history.value.next)}#earlier`} className={LINK} rel="next">Next questions</a>
            ) : null}
          </div>
        </>
      )}
    </div>
  );
}
