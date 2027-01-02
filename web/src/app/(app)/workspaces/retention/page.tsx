import Link from 'next/link';
import { Alert, BUTTON, FIELD, Info, LINK } from '@/components/Notice';
import { one } from '@/lib/imports';
import { FORBIDDEN_TEXT, formProblem, UNREACHABLE_TEXT } from '@/lib/messages';
import { first, pageCaller, unavailableText, type Params } from '@/lib/page';
import { confirmation, months, preview, RETENTION, setting } from '@/lib/retention';

const problems = {
  forbidden: FORBIDDEN_TEXT,
  stale: 'The date or count has changed. Check the new figures before confirming.',
  changed: 'The workspace or preview has changed. Check the setting and preview it again.',
  unreachable: UNREACHABLE_TEXT,
};
const action = '/actions/workspaces/retention';
const duration = (value: number) => value + (value === 1 ? ' month' : ' months');

export default async function RetentionPage({ searchParams }: { searchParams: Promise<Params> }) {
  const page = await pageCaller();
  if (!page) return null;
  const { caller, session: { workspace } } = page;
  const title = <h1 className="break-words text-2xl font-semibold">Comment retention for <bdi>{workspace.name}</bdi></h1>;
  const current = await one(caller, '', setting);
  const missing = 'This workspace is no longer available.';
  if (current.kind !== 'ok') return <>{title}<Alert>{unavailableText(current, missing)}</Alert></>;
  const saved = current.value.months;
  const query = await searchParams;
  const owner = workspace.role === 'owner';
  const period = owner ? months(query.months) : null;
  const check = period ? await one(caller, '/retention/preview?months=' + period, (data) => preview(data, period)) : null;
  const error = first(query.error);
  const invalid = error === 'months' || (query.months !== undefined && !period);
  const problem = formProblem(problems, error, first(query.wait));
  const workspaceField = <input type="hidden" name="workspace_id" value={workspace.id} />;

  return (
    <div className="max-w-xl space-y-4">
      {title}
      {query.saved === '1' ? <Info>Setting saved.</Info> : null}
      <p><strong>{saved === null ? 'Automatic deletion is off.' : 'Comments are kept for ' + duration(saved) + '.'}</strong></p>
      <p>The daily check uses the comment date, or the time it was stored if it has no date.
        At 01:15 UTC it deletes comments strictly before midnight UTC on the day of the check minus the chosen months.
        It uses the last day of the month when needed and keeps comments exactly at the cut-off.
        A newly imported comment with an older date goes at the next check.</p>
      <p>Deleted comments cannot be brought back. Answers and drafts keep their text and lose the affected quotes.
        An investigation that used a deleted comment is cancelled, even if it is waiting for approval.
        An unfinished import still holds the original rows in its upload. Copies stay in the nightly backups until those backups are replaced.</p>
      {!owner ? <p>Only an owner can change this setting.</p> : (
        <>
          {problem ? <Alert>{problem}</Alert> : null}
          {check && check.kind !== 'ok' ? <Alert>{unavailableText(check, missing)}</Alert> : null}
          {check?.kind === 'ok' ? (
            <form method="post" action={action} aria-label="Confirm retention" className="space-y-4">
              {workspaceField}
              <input type="hidden" name="months" value={check.value.months} />
              <input type="hidden" name="count" value={check.value.count} />
              <input type="hidden" name="before" value={check.value.before} />
              <input type="hidden" name="proof" value={confirmation(caller, check.value)} />
              <p>With {duration(check.value.months)}, the next check would delete <strong>{check.value.count} {check.value.count === 1 ? 'comment' : 'comments'}</strong> dated before <time>{check.value.before}</time> at 00:00 UTC. The count can change before then.</p>
              <p className="flex items-center gap-4">
                <button className={BUTTON} name="action" value="confirm">Confirm {duration(check.value.months)}</button>
                <Link className={LINK} href={RETENTION} prefetch={false}>Choose again</Link>
              </p>
            </form>
          ) : (
            <form method="post" action={action} aria-label="Preview retention" className="space-y-4">
              {workspaceField}
              <div>
                <label htmlFor="months" className="block text-sm font-medium">Months to keep comments (1 to 120)</label>
                <input id="months" name="months" inputMode="numeric" className={FIELD} defaultValue={saved ?? ''}
                  aria-invalid={invalid || undefined} aria-describedby={invalid ? 'months-error' : undefined} />
                {invalid ? <p id="months-error" role="alert" className="mt-1 text-sm text-red-800">Enter a whole number from 1 to 120.</p> : null}
              </div>
              <button className={BUTTON} name="action" value="preview">Preview deletion</button>
            </form>
          )}
          {saved !== null ? (
            <form method="post" action={action}>
              {workspaceField}
              <button className={LINK} name="action" value="off">Switch off automatic deletion</button>
            </form>
          ) : null}
        </>
      )}
    </div>
  );
}
