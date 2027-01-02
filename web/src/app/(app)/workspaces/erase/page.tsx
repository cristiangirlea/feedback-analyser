import Link from 'next/link';
import { Alert, FIELD, LINK } from '@/components/Notice';
import { ERASE_PROBLEMS } from '@/lib/erase';
import { FORBIDDEN_TEXT, formProblem } from '@/lib/messages';
import { first, pageCaller, unavailableText, type Params } from '@/lib/page';
import { listWorkspaces } from '@/lib/session';

export default async function EraseWorkspacePage({ searchParams }: { searchParams: Promise<Params> }) {
  const page = await pageCaller();
  if (!page) return null;
  const { workspace } = page.session;
  const title = <h1 className="break-words text-2xl font-semibold">Erase <bdi className="whitespace-pre-wrap">{workspace.name}</bdi>?</h1>;
  if (workspace.role !== 'owner') return <>{title}<Alert testId="not-allowed">{FORBIDDEN_TEXT}</Alert></>;

  const list = await listWorkspaces(page.caller.token, page.caller.address);
  if (list.kind !== 'ok') return <>{title}<Alert>{unavailableText(list, ERASE_PROBLEMS.missing)}</Alert></>;
  const last = !list.more && !list.workspaces.some((item) => item.id !== workspace.id);
  const query = await searchParams;
  const code = first(query.error);
  const nameError = code === 'name' || code === 'both';
  const passwordError = code === 'password' || code === 'both';
  const problem = formProblem(ERASE_PROBLEMS, code, first(query.wait));

  return (
    <div className="max-w-xl space-y-4">
      {title}
      <p>
        This permanently deletes the sources, uploads, comments, themes, answers, investigations, drafts,
        invitations, tokens and audit log. All members lose access to this workspace. Their accounts stay.
        If an upload cannot be deleted straight away, the app tries again every ten minutes.
      </p>
      <p>
        To keep a copy, <Link href="/workspaces#export" prefetch={false} className={LINK}>export this workspace</Link> first.
        Open the ZIP and check its files before you erase anything.
      </p>
      <p><strong>This cannot be undone.</strong> Copies stay in the nightly backups until those backups are replaced.</p>
      {last ? (
        <p>
          This is your only workspace. Afterwards you cannot sign in until someone invites you and you accept.
          You can create another workspace first through the API.
        </p>
      ) : null}
      {problem && !nameError && !passwordError ? <Alert>{problem}</Alert> : null}
      <form method="post" action="/actions/workspaces/erase" aria-label="Erase workspace" className="space-y-4">
        <input type="hidden" name="workspace_id" value={workspace.id} />
        <div>
          <label htmlFor="name" className="block text-sm font-medium">Workspace name</label>
          <input id="name" name="name" required autoComplete="off" spellCheck={false} className={FIELD}
            autoFocus={nameError} aria-invalid={nameError || undefined} aria-describedby={nameError ? 'name-error' : undefined} />
          {nameError ? <p id="name-error" role="alert" className="mt-1 text-sm text-red-800">{ERASE_PROBLEMS.name}</p> : null}
        </div>
        <div>
          <label htmlFor="password" className="block text-sm font-medium">Password</label>
          <input id="password" name="password" type="password" required autoComplete="current-password" className={FIELD}
            autoFocus={passwordError && !nameError} aria-invalid={passwordError || undefined} aria-describedby={passwordError ? 'password-error' : undefined} />
          {passwordError ? <p id="password-error" role="alert" className="mt-1 text-sm text-red-800">{ERASE_PROBLEMS.password}</p> : null}
        </div>
        <p className="flex items-center gap-4">
          <button type="submit" className="rounded bg-red-800 px-4 py-2 font-medium text-white focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2">
            Erase workspace
          </button>
          <Link href="/workspaces" prefetch={false} className={LINK}>Keep it</Link>
        </p>
      </form>
    </div>
  );
}
