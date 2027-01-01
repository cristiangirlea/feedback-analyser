import Link from 'next/link';
import { Summary } from '@/components/Investigation';
import { Alert, LINK } from '@/components/Notice';
import { STATES } from '@/lib/investigation-shapes';
import { queueQuery, readQueue } from '@/lib/investigations';
import { OTHER_WORKSPACE_TEXT } from '@/lib/messages';
import { first, pageCaller, unavailableText, type Params } from '@/lib/page';

export default async function QueuePage({ searchParams }: { searchParams: Promise<Params> }) {
  const page = await pageCaller();
  if (!page) return null;
  const query = await searchParams;
  const workspace = page.caller.workspaceId;
  const status = first(query.status);
  const cursor = first(query.cursor);
  const heading = <h1 className="text-2xl font-semibold">Investigations</h1>;
  const address = (filter?: string, after?: string) => `/investigations?${queueQuery(workspace, filter, after)}`;
  const all = <Link href={address()} prefetch={false} className={LINK}>All investigations</Link>;
  if (query.workspace !== undefined && query.workspace !== String(workspace)) {
    return <>{heading}<Alert>{OTHER_WORKSPACE_TEXT}</Alert>{all}</>;
  }
  const result = await readQueue(page.caller, status, cursor);
  if (result.kind !== 'ok') {
    const text = result.kind === 'invalid' ? 'Choose a status or start again from the first page.' : unavailableText(result, 'The queue is unavailable.');
    return <>{heading}<Alert>{text}</Alert>{all}</>;
  }
  const { rows, waiting, total, next } = result.value;
  return (
    <>
      {heading}
      <p className="mt-2">
        <Link href={address('awaiting_approval')} prefetch={false} className={LINK}>{waiting} awaiting approval</Link>
      </p>
      <nav aria-label="Filter by status" className="mt-4 flex flex-wrap gap-3 text-sm">
        {Object.entries({ '': 'All', ...STATES }).map(([key, label]) => (
          <Link key={key} href={address(key)} prefetch={false} aria-current={key === (status ?? '') ? 'page' : undefined}
            className={`${LINK} aria-[current=page]:font-bold`}>{label}</Link>
        ))}
      </nav>
      <p className="mt-6">
        <Link href={address(status)} prefetch={false} className={LINK}>{total} {total === 1 ? 'investigation' : 'investigations'}</Link>, newest first
      </p>
      {!rows.length ? <p className="mt-4">
        {cursor ? 'There are no more investigations.' : status ? 'No investigations have this status.' : 'There are no investigations yet.'}{' '}
        An editor or owner can start one from an open <Link href="/themes" prefetch={false} className={LINK}>theme</Link> or its alerts.
      </p> : null}
      <ol className="my-3 divide-y divide-slate-300 border-y border-slate-300">
        {rows.map((run) => (
          <li key={run.id} className="py-4">
            <h2 className="font-semibold">
              {/* A full load, so that going back from unsaved edits asks first. */}
              <a href={`/investigations/${run.id}?${queueQuery(workspace, status, cursor)}`} className={LINK}>Investigation {run.id}</a>
            </h2>
            <Summary run={run} />
          </li>
        ))}
      </ol>
      <div className="flex flex-wrap gap-4">
        {cursor ? <Link href={address(status)} className={LINK} prefetch={false}>First page</Link> : null}
        {next ? <Link href={address(status, next)} className={LINK} prefetch={false} rel="next">Next investigations</Link> : null}
      </div>
    </>
  );
}
