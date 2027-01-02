import { redirect } from 'next/navigation';
import LoginForm from '@/components/LoginForm';
import { EXPIRED_TEXT, UNREVOKED_TEXT, signInProblem } from '@/lib/messages';
import { readSession } from '@/lib/session';

export default async function LoginPage({ searchParams }: { searchParams: Promise<Record<string, string | string[] | undefined>> }) {
  const params = await searchParams;
  const expired = params.expired === '1';

  // Someone who is still signed in goes on to the app.
  if (!expired) {
    const state = await readSession();
    if (state.kind === 'signed_in') redirect('/');
  }

  const problem = signInProblem(params.error, params.wait);
  return (
    <main className="mx-auto max-w-sm p-6 pt-16">
      <LoginForm
        notice={expired ? EXPIRED_TEXT : params.notice === 'erased' ? 'The workspace has been erased. You are signed out.' : undefined}
        warning={params.notice === 'unrevoked' ? UNREVOKED_TEXT : undefined}
        initial={problem ? [problem] : []}
      />
    </main>
  );
}
