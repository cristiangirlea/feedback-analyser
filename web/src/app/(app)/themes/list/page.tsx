import Link from 'next/link';
import { Alert, Info, LINK } from '@/components/Notice';
import { HEADING, ThemeRow } from '@/components/Theme';
import { formProblem, OTHER_WORKSPACE_TEXT } from '@/lib/messages';
import { first, pageCaller, unavailableText, type Params } from '@/lib/page';
import { PROBLEMS } from '@/lib/theme-edits';
import { STATUSES } from '@/lib/theme-shapes';
import { themeList } from '@/lib/themes';

const LABELS = { active: 'Active', proposed: 'Proposed', archived: 'Archived', merged: 'Merged' };

export default async function ThemeListPage({ searchParams }: { searchParams: Promise<Params> }) {
  const page = await pageCaller();
  if (!page) return null;
  const query = await searchParams;
  const workspace = String(page.caller.workspaceId);
  const problem = formProblem(PROBLEMS, first(query.error), first(query.wait));
  const heading = <h1 className="text-2xl font-semibold">All themes</h1>;
  if (query.workspace && query.workspace !== workspace) {
    return <>{heading}<Alert>{OTHER_WORKSPACE_TEXT}</Alert><Link href="/themes" className={LINK}>Themes in this workspace</Link></>;
  }
  const lists = await themeList(page.caller, Object.fromEntries(STATUSES.map((status) => [status, first(query[status])])));

  return (
    <>
      {heading}
      <Link href="/themes" prefetch={false} className={LINK}>Theme board</Link>
      {query.notice === 'accept' ? <Info>The theme is now active.</Info> : null}
      {problem ? <Alert>{problem}</Alert> : null}
      {lists.every(({ list }) => list.kind === 'ok' && list.value.total === 0) ? (
        <p className="mt-4">There are no themes yet. Import comments and run grouping to bring related segments together.</p>
      ) : lists.map(({ status, list }) => (
        <section key={status} aria-label={LABELS[status]}>
          <h2 className={HEADING}>{LABELS[status]}</h2>
          {status === 'proposed' ? <p className="text-sm text-slate-700">These themes wait for a person to review them.</p> : null}
          {list.kind !== 'ok' ? <Alert>{unavailableText(list, 'The themes could not be listed.')}</Alert> : (
            <>
              <p className="mt-1 text-sm">
                <Link href={`/themes/list?workspace=${workspace}#${status}`} prefetch={false} className={LINK}>
                  {list.value.total} {list.value.total === 1 ? 'theme' : 'themes'}
                </Link>
              </p>
              <ul id={status} className="divide-y divide-slate-300 border-b border-slate-300">
                {list.value.rows.map((theme) => <ThemeRow key={theme.id} theme={theme} />)}
              </ul>
              {list.value.next ? (
                <Link href={`/themes/list?workspace=${workspace}&${status}=${encodeURIComponent(list.value.next)}#${status}`} prefetch={false} className={LINK}>
                  Next {status} themes
                </Link>
              ) : null}
            </>
          )}
        </section>
      ))}
    </>
  );
}
