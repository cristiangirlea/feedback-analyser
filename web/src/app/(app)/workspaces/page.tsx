import { headers } from 'next/headers';
import Link from 'next/link';
import { redirect } from 'next/navigation';
import { LINK } from '@/components/Notice';
import { clientAddress } from '@/lib/address';
import { SIGN_IN_AGAIN, failureText } from '@/lib/failure';
import { CREDENTIALS_TEXT, UNREACHABLE_TEXT, rateLimitText, switchFailure, waitFrom } from '@/lib/messages';
import { listWorkspaces, readSession } from '@/lib/session';

// Each problem belongs to the control it is about; a failure of the service belongs to the page.
type Problem = { about: 'workspace' | 'password' | 'page'; text: string };

function problem(params: Record<string, string | string[] | undefined>): Problem | null {
  switch (params.error) {
    case 'workspace':
      return { about: 'workspace', text: 'Choose one of your workspaces.' };
    case 'password':
      return { about: 'password', text: 'Enter your password.' };
    case 'export-busy':
      return { about: 'page', text: 'An export of this workspace is already in progress. Try again when it finishes.' };
    case 'export-changed':
      return { about: 'page', text: 'Your workspace has changed. Check the current workspace before downloading.' };
    case 'credentials':
      return { about: 'password', text: CREDENTIALS_TEXT };
    case 'rate':
      return { about: 'page', text: rateLimitText(waitFrom(params.wait)) };
    case 'unreachable':
      return { about: 'page', text: UNREACHABLE_TEXT };
    default: {
      const text = switchFailure(params.error);
      return text ? { about: 'page', text } : null;
    }
  }
}

export default async function WorkspacesPage({ searchParams }: { searchParams: Promise<Record<string, string | string[] | undefined>> }) {
  const state = await readSession();
  const params = await searchParams;
  const alert = 'rounded border border-red-300 bg-red-50 p-3 text-red-900';
  // How a switch ended is said even when the rest of the page cannot be shown.
  const ended = switchFailure(params.error);
  const outcome = ended ? (
    <p data-testid="switch-problem" role="alert" className={`mt-4 max-w-xl ${alert}`}>
      {ended}
    </p>
  ) : null;
  if (state.kind !== 'signed_in') return outcome;

  const { workspace, token } = state.session;
  const list = await listWorkspaces(token, clientAddress(await headers()));
  const found = problem(params);
  const chosen = Number(params.to);

  if (list.kind !== 'ok') {
    const text = failureText(list);
    // The token was refused after the session was read: the person signs in again.
    if (text === null) redirect(SIGN_IN_AGAIN);
    return (
      <>
        <h1 className="text-2xl font-semibold">Switch workspace</h1>
        <p data-testid="service-problem" role="alert" className={`mt-4 ${alert}`}>
          {text}
        </p>
        {outcome}
      </>
    );
  }

  const aboutWorkspace = found?.about === 'workspace';
  const aboutPassword = found?.about === 'password';
  const firstOther = list.workspaces.find((w) => w.id !== workspace.id)?.id;

  return (
    <>
      <h1 className="text-2xl font-semibold">Switch workspace</h1>
      <p className="mt-2 text-sm text-slate-700">
        A workspace has its own sign-in, so enter your password to move to another one.
      </p>
      {outcome ??
        (found?.about === 'page' ? (
          <p data-testid="service-problem" role="alert" className={`mt-4 max-w-xl ${alert}`}>
            {found.text}
          </p>
        ) : null)}
      <form method="post" action="/session/switch" className="mt-6 max-w-sm space-y-4">
        <fieldset
          role="radiogroup"
          aria-invalid={aboutWorkspace ? true : undefined}
          aria-describedby={[aboutWorkspace ? 'workspace-error' : '', list.more ? 'workspaces-more' : ''].join(' ').trim() || undefined}
        >
          <legend className="text-sm font-medium">Your workspaces</legend>
          <ul className="mt-2 space-y-2">
            {list.workspaces.map((w) => (
              <li key={w.id}>
                <label className="flex items-center gap-2">
                  <input
                    type="radio"
                    name="workspace_id"
                    value={w.id}
                    required
                    defaultChecked={w.id === chosen && w.id !== workspace.id}
                    disabled={w.id === workspace.id}
                    autoFocus={aboutWorkspace && w.id === firstOther}
                  />
                  <span>
                    {w.name} ({w.role}){w.id === workspace.id ? ', current' : ''}
                  </span>
                </label>
              </li>
            ))}
          </ul>
          {list.more ? (
            <p id="workspaces-more" data-testid="workspaces-more" className="mt-2 text-sm text-slate-700">
              You have more than {list.workspaces.length} workspaces; only that many are listed here.
            </p>
          ) : null}
          {aboutWorkspace ? (
            <p id="workspace-error" role="alert" className="mt-1 text-sm text-red-800">
              {found.text}
            </p>
          ) : null}
        </fieldset>
        <div>
          <label htmlFor="password" className="block text-sm font-medium">
            Password
          </label>
          <input
            id="password"
            name="password"
            type="password"
            autoComplete="current-password"
            required
            autoFocus={aboutPassword}
            aria-invalid={aboutPassword ? true : undefined}
            aria-describedby={aboutPassword ? 'password-error' : undefined}
            className="mt-1 w-full rounded border border-slate-400 px-3 py-2"
          />
          {aboutPassword ? (
            <p id="password-error" role="alert" className="mt-1 text-sm text-red-800">
              {found.text}
            </p>
          ) : null}
        </div>
        <button
          type="submit"
          className="rounded bg-slate-900 px-4 py-2 font-medium text-white focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2"
        >
          Switch
        </button>
      </form>
      <section id="export" className="mt-8 max-w-xl space-y-3 border-t pt-4" aria-labelledby="export-heading">
        <h2 id="export-heading" className="text-xl font-semibold">Export this workspace</h2>
        {workspace.role === 'owner' ? (
          <>
            <p>
              Download the sources, masked comments, labels, sentiment, themes, questions and answers,
              citations, investigations, drafts and decisions for <bdi>{workspace.name}</bdi>.
              The ZIP contains plain text files and a guide to reading them.
            </p>
            <p>
              It leaves out uploads, account details, tokens, hashes, vectors, the audit log and failure records.
              Masking can miss personal details. Keep the download private.
            </p>
            <a className={LINK} href={`/workspaces/${workspace.id}/export`}>Download workspace ZIP</a>
          </>
        ) : <p>Your role in this workspace does not allow you to export it.</p>}
      </section>
      <p className="mt-8 border-t pt-4">
        <Link href="/workspaces/retention" prefetch={false} className={LINK}>Comment retention</Link>
      </p>
      {workspace.role === 'owner' ? (
        <p className="mt-4 text-red-800">
          <Link href="/workspaces/erase" prefetch={false} className={LINK}>Erase this workspace</Link>
        </p>
      ) : null}
    </>
  );
}
