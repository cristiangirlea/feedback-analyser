import Link from 'next/link';
import { DraftForm } from '@/components/DraftForm';
import { Source } from '@/components/Evidence';
import { Summary } from '@/components/Investigation';
import { Alert, LINK } from '@/components/Notice';
import { Progress } from '@/components/Progress';
import { HEADING, NAME } from '@/components/Theme';
import { commentsAddress, NO_FILTER } from '@/lib/comment-shapes';
import { NO_SUCH, one } from '@/lib/imports';
import { KINDS, publicInvestigation, type Draft, type Period } from '@/lib/investigation-shapes';
import { canDownload, queueQuery } from '@/lib/investigations';
import { formProblem, OTHER_WORKSPACE_TEXT, UNREACHABLE_TEXT } from '@/lib/messages';
import { first, idOf, pageCaller, unavailableText, type Params } from '@/lib/page';

function Figures({ workspace, theme, period }: { workspace: number; theme: number; period: Period }) {
  const { from, to, share } = period;
  const filter = { ...NO_FILTER, from, to };
  const figures = [
    ['Comments', period.comments, filter],
    ['Mentions', period.mentions, { ...filter, theme }],
    ['Negative', period.negative, { ...filter, theme, themeSentiment: 'negative' }],
    ['Mixed', period.mixed, { ...filter, theme, themeSentiment: 'mixed' }],
  ] as const;
  return (
    <section className="mt-4 border-t border-slate-300 pt-2">
      <h3 className="font-medium">{from} to {to}</h3>
      <dl className="mt-2 space-y-1 tabular-nums">
        {figures.map(([name, count, query]) => (
          <div className="flex justify-between gap-2" key={name}>
            <dt>{name}</dt>
            <dd><Link href={commentsAddress(workspace, query)} prefetch={false} className={LINK} target="_blank" rel="noopener"
              aria-label={`${count} ${name.toLowerCase()} from ${from} to ${to} (opens in another tab)`}>{count}</Link></dd>
          </div>
        ))}
        <div className="flex justify-between gap-2">
          <dt>Share of comments</dt><dd>{share === null ? 'Unavailable' : `${(share * 100).toFixed(1)}%`}</dd>
        </div>
      </dl>
    </section>
  );
}

function ReadDraft({ draft }: { draft: Draft }) {
  return (
    <div className="space-y-3">
      <h2 className={HEADING}>Draft</h2>
      <h3 className="font-medium">What changed</h3>
      <p>{draft.changed}</p>
      <h3 className="font-medium">Possible cause (a guess)</h3>
      <p>{draft.cause_guess}</p>
      <h3 className="font-medium">{KINDS[draft.type]}</h3>
      <p className="whitespace-pre-wrap">{draft.text}</p>
      <h2 className={HEADING}>Evidence</h2>
      {draft.lost_evidence ? <p>No evidence remains for this draft.</p> : null}
      <ol className="divide-y divide-slate-300">
        {draft.evidence.map((item, index) => (
          <li key={index} className="space-y-1 py-3">
            <Source item={item} />
            {!item.deleted ? <blockquote className="whitespace-pre-wrap"><bdi>{item.quote}</bdi></blockquote> : null}
          </li>
        ))}
      </ol>
    </div>
  );
}

export default async function InvestigationPage({ params, searchParams }: {
  params: Promise<{ investigation: string }>; searchParams: Promise<Params>;
}) {
  const page = await pageCaller();
  if (!page) return null;
  const id = idOf((await params).investigation);
  const query = await searchParams;
  const workspace = page.caller.workspaceId;
  const filter = queueQuery(workspace, first(query.status), first(query.cursor));
  const back = <Link href={`/investigations?${filter}`} prefetch={false} className={LINK}>Back to the queue</Link>;
  if (query.workspace !== undefined && query.workspace !== String(workspace)) return <>{back}<Alert>{OTHER_WORKSPACE_TEXT}</Alert></>;
  const result = id ? await one(page.caller, `/investigations/${id}`, (value) => publicInvestigation(value, id)) : NO_SUCH;
  if (result.kind !== 'ok') return <>{back}<h1 className="text-2xl font-semibold">Investigation</h1>
    <Alert>{unavailableText(result, 'This investigation does not exist.')}</Alert>
    {result.kind === 'rate_limited' || result.kind === 'unreachable' ? <Progress href={`/investigations/${id}?${filter}`} /> : null}</>;
  const run = result.value;
  const { draft } = run;
  const problem = formProblem({ unreachable: UNREACHABLE_TEXT }, first(query.error), first(query.wait));
  return (
    <div className={NAME}>
      {back}
      <h1 className="my-2 text-2xl font-semibold">Investigation {run.id}</h1>
      <Summary run={run} />
      {problem ? <Alert>{problem}</Alert> : null}
      {run.status === 'queued' || run.status === 'running' ? <Progress href={`/investigations/${run.id}?${filter}`} /> : null}
      {canDownload(run) ? (
        <div className="mt-4 flex flex-wrap gap-4">
          <a className={LINK} href={`/investigations/${run.id}/export?format=markdown`}>Download Markdown</a>
          <a className={LINK} href={`/investigations/${run.id}/export?format=json`}>Download JSON</a>
        </div>
      ) : null}
      {draft ? (
        <>
          <p className="mt-3 text-sm">{draft.doubt ? 'The model was unsure about the evidence.' : 'The model expressed no doubt.'}</p>
          <div className="grid gap-x-8 md:grid-cols-[minmax(0,1fr)_18rem]">
            <aside className="md:col-start-2 md:row-start-1">
              <h2 className={HEADING}>Figures</h2>
              <Figures workspace={workspace} theme={run.theme.id} period={draft.figures.first} />
              <Figures workspace={workspace} theme={run.theme.id} period={draft.figures.second} />
              <p className="mt-2 text-sm text-slate-700">Figures are from the investigation. Links open the comments available now.</p>
            </aside>
            <div className="min-w-0 md:col-start-1 md:row-start-1">
              {page.canEdit && run.status === 'awaiting_approval' && draft.status === 'pending'
                ? <DraftForm key={run.id} id={run.id} initial={draft} /> : <ReadDraft draft={draft} />}
            </div>
          </div>
        </>
      ) : null}
    </div>
  );
}
