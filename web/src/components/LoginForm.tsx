'use client';

import { useRouter } from 'next/navigation';
import { useEffect, useRef, useState, useSyncExternalStore, type FormEvent } from 'react';
import { UNREACHABLE_TEXT, type Field, type Problem } from '@/lib/messages';

type WorkspaceChoice = { id: number; name: string; role: string };
type Answer = {
  error?: string;
  message?: string;
  fields?: Partial<Record<Field, string>>;
  workspaces?: WorkspaceChoice[];
};

const subscribe = () => () => {};

export default function LoginForm({ notice, warning, initial }: { notice?: string; warning?: string; initial: Problem[] }) {
  const [workspaces, setWorkspaces] = useState<WorkspaceChoice[]>([]);
  const [problems, setProblems] = useState<Problem[]>(initial);
  const [busy, setBusy] = useState(false);
  // False in the server's markup and true once this script runs; the form works either way.
  const interactive = useSyncExternalStore(subscribe, () => true, () => false);
  const router = useRouter();
  const emailRef = useRef<HTMLInputElement>(null);
  const passwordRef = useRef<HTMLInputElement>(null);
  const workspaceRef = useRef<HTMLSelectElement>(null);

  // Focus moves to the workspace choice once it has been drawn.
  useEffect(() => {
    if (workspaces.length > 0) workspaceRef.current?.focus();
  }, [workspaces]);

  const about = (field: Field) => problems.find((p) => p.field === field)?.text;
  // A workspace problem with no list to choose from has no control of its own, so it is said for the form.
  const general = problems.filter((p) => !p.field || (p.field === 'workspace' && workspaces.length === 0));

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setBusy(true);
    // The old message goes first, so the one shown afterwards belongs to this attempt.
    setProblems([]);
    const form = new FormData(event.currentTarget);
    const body: Record<string, unknown> = { email: form.get('email'), password: form.get('password') };
    if (workspaces.length > 0) body.workspace_id = Number(form.get('workspace_id'));

    let status = 0;
    let answer: Answer = {};
    try {
      const response = await fetch('/session/login', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(body),
        credentials: 'same-origin',
      });
      status = response.status;
      answer = (await response.json()) as Answer;
    } catch {
      answer = { error: 'unreachable', message: UNREACHABLE_TEXT };
    }

    if (status === 200) {
      router.replace('/');
      router.refresh();
      return;
    }
    setBusy(false);

    if (answer.error === 'workspace' && Array.isArray(answer.workspaces)) {
      setWorkspaces(answer.workspaces);
      setProblems([{ field: 'workspace', text: String(answer.message) }]);
      return;
    }
    if (answer.error === 'field' && answer.fields) {
      const list: Problem[] = Object.entries(answer.fields).map(([field, text]) => ({ field: field as Field, text: String(text) }));
      setProblems(list);
      // Focus goes to the first control with a problem.
      const first = list[0]?.field;
      (first === 'password' ? passwordRef : first === 'workspace' ? workspaceRef : emailRef).current?.focus();
      return;
    }
    setProblems([{ text: String(answer.message ?? 'Something went wrong. Try again.') }]);
    if (answer.error === 'credentials') passwordRef.current?.select();
  }

  return (
    <form
      method="post"
      action="/session/login"
      onSubmit={submit}
      noValidate
      data-interactive={interactive ? 'true' : undefined}
      className="space-y-4"
      aria-labelledby="sign-in-heading"
    >
      <h1 id="sign-in-heading" className="text-xl font-semibold">
        Sign in
      </h1>
      {notice ? (
        <p role="status" className="rounded border border-amber-300 bg-amber-50 p-3 text-sm">
          {notice}
        </p>
      ) : null}
      {warning ? (
        <p data-testid="sign-out-warning" role="alert" className="rounded border border-amber-300 bg-amber-50 p-3 text-sm">
          {warning}
        </p>
      ) : null}
      {general.length > 0 ? (
        <p data-testid="sign-in-problem" role="alert" className="rounded border border-red-300 bg-red-50 p-3 text-sm text-red-900">
          {general[0].text}
        </p>
      ) : null}

      <div>
        <label htmlFor="email" className="block text-sm font-medium">
          Email
        </label>
        <input
          ref={emailRef}
          id="email"
          name="email"
          type="email"
          autoComplete="username"
          required
          autoFocus={initial[0]?.field === 'email'}
          aria-invalid={about('email') ? true : undefined}
          aria-describedby={about('email') ? 'email-error' : undefined}
          className="mt-1 w-full rounded border border-slate-400 px-3 py-2"
        />
        {about('email') ? (
          <p id="email-error" className="mt-1 text-sm text-red-800">
            {about('email')}
          </p>
        ) : null}
      </div>

      <div>
        <label htmlFor="password" className="block text-sm font-medium">
          Password
        </label>
        <input
          ref={passwordRef}
          id="password"
          name="password"
          type="password"
          autoComplete="current-password"
          required
          autoFocus={initial[0]?.field === 'password'}
          aria-invalid={about('password') ? true : undefined}
          aria-describedby={about('password') ? 'password-error' : undefined}
          className="mt-1 w-full rounded border border-slate-400 px-3 py-2"
        />
        {about('password') ? (
          <p id="password-error" className="mt-1 text-sm text-red-800">
            {about('password')}
          </p>
        ) : null}
      </div>

      {workspaces.length > 0 ? (
        <div>
          <label htmlFor="workspace_id" className="block text-sm font-medium">
            Workspace
          </label>
          <select
            ref={workspaceRef}
            id="workspace_id"
            name="workspace_id"
            required
            aria-describedby={about('workspace') ? 'workspace-hint' : undefined}
            className="mt-1 w-full rounded border border-slate-400 px-3 py-2"
          >
            {workspaces.map((w) => (
              <option key={w.id} value={w.id}>
                {w.name} ({w.role})
              </option>
            ))}
          </select>
          {about('workspace') ? (
            <p id="workspace-hint" className="mt-1 text-sm text-slate-700">
              {about('workspace')}
            </p>
          ) : null}
        </div>
      ) : null}

      <button
        type="submit"
        disabled={busy}
        className="rounded bg-slate-900 px-4 py-2 font-medium text-white focus:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:ring-slate-900 disabled:opacity-60"
      >
        Sign in
      </button>
    </form>
  );
}
