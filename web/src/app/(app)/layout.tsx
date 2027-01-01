import Link from 'next/link';
import { redirect } from 'next/navigation';
import { queueQuery, readQueue } from '@/lib/investigations';
import { pageCaller } from '@/lib/page';
import { readSession } from '@/lib/session';
import { SIGN_IN_AGAIN, failureText } from '@/lib/failure';

function SignOut() {
  return (
    <form method="post" action="/session/logout">
      <button type="submit" className="underline focus-visible:outline focus-visible:outline-2">
        Sign out
      </button>
    </form>
  );
}

export default async function AppLayout({ children }: { children: React.ReactNode }) {
  const state = await readSession();
  if (state.kind === 'anonymous') redirect('/login');

  if (state.kind !== 'signed_in') {
    const text = failureText(state);
    // The request for that page is where the cookie of the refused token is cleared.
    if (text === null) redirect(SIGN_IN_AGAIN);
    return (
      <main className="mx-auto max-w-xl p-6 pt-16">
        <h1 className="text-xl font-semibold">Cannot show this page</h1>
        <p data-testid="service-problem" role="alert" className="mt-4 rounded border border-red-300 bg-red-50 p-3 text-red-900">
          {text}
        </p>
        {/* A page may still have something to say, such as how the switch that led here ended. */}
        {children}
        <div className="mt-4 text-sm">
          <SignOut />
        </div>
      </main>
    );
  }

  const { user, workspace } = state.session;
  const page = await pageCaller();
  const queue = page && await readQueue(page.caller, 'awaiting_approval', undefined, 1);
  if (queue?.kind === 'expired') redirect(SIGN_IN_AGAIN);
  return (
    <>
      <a
        href="#content"
        className="sr-only focus:not-sr-only focus:absolute focus:left-2 focus:top-2 focus:rounded focus:bg-white focus:p-2"
      >
        Skip to content
      </a>
      <header className="border-b border-slate-300 bg-white">
        <div className="mx-auto flex max-w-4xl flex-wrap items-center justify-between gap-3 p-4">
          <p className="font-semibold">Feedback analyser</p>
          <nav aria-label="Account" className="flex min-w-0 flex-wrap [overflow-wrap:anywhere] items-center gap-4 text-sm">
            <p>
              Signed in as <span data-testid="user-name" className="font-medium">{user.name}</span>
            </p>
            <p>
              Workspace <span data-testid="workspace-name" className="font-medium">{workspace.name}</span>, role{' '}
              <span data-testid="workspace-role" className="font-medium">{workspace.role}</span>
            </p>
            <Link href="/sources" prefetch={false} className="underline focus-visible:outline focus-visible:outline-2">
              Sources
            </Link>
            <Link href="/comments" prefetch={false} className="underline focus-visible:outline focus-visible:outline-2">
              Comments
            </Link>
            <Link href="/themes" prefetch={false} className="underline focus-visible:outline focus-visible:outline-2">
              Themes
            </Link>
            <Link href="/ask" prefetch={false} className="underline focus-visible:outline focus-visible:outline-2">
              Ask
            </Link>
            <span>
              {/* A link inside the site keeps this header, and with it an old count. */}
              <a href={`/investigations?${queueQuery(workspace.id)}`} className="underline focus-visible:outline focus-visible:outline-2">
                Investigations
              </a>
              {queue?.kind === 'ok' ? <> (<a href={`/investigations?${queueQuery(workspace.id, 'awaiting_approval')}`}
                className="underline focus-visible:outline focus-visible:outline-2">{queue.value.waiting} waiting</a>)</> : null}
            </span>
            <Link href="/workspaces" prefetch={false} className="underline focus-visible:outline focus-visible:outline-2">
              Switch workspace
            </Link>
            <SignOut />
          </nav>
        </div>
      </header>
      <main id="content" tabIndex={-1} className="mx-auto max-w-4xl p-6">
        {children}
      </main>
    </>
  );
}
