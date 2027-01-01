'use client';

import Link from 'next/link';
import { useEffect, useRef, useState, useSyncExternalStore, type FormEvent } from 'react';
import { askProblem } from '@/lib/ask';
import { waitFrom } from '@/lib/messages';
import { positiveInteger, record } from '@/lib/shape';
import type { FilterForm } from '@/lib/sent-filter';
import { FilterFields } from './FilterFields';
import { Alert, BUTTON, FIELD, LINK } from './Notice';

const subscribe = () => () => {};

export function AskForm({ workspace, form, sources, themeName, error, wait }: {
  workspace: number; form: FilterForm; sources: { id: number; name: string }[];
  themeName?: string; error?: string; wait?: string;
}) {
  const interactive = useSyncExternalStore(subscribe, () => true, () => false);
  const sending = useRef(false);
  const mounted = useRef(true);
  const [busy, setBusy] = useState(false);
  const [failure, setFailure] = useState({ code: error, wait: waitFrom(wait) });
  const problem = askProblem(failure.code, failure.wait);
  const earlier = `/ask?workspace=${workspace}#earlier`;

  // An answer that comes after the person moved on must not take them off the new page.
  useEffect(() => {
    mounted.current = true;
    return () => { mounted.current = false; };
  }, []);

  useEffect(() => {
    if (failure.code) document.getElementById(problem?.field ?? 'ask-error')?.focus();
  }, [failure, problem?.field]);

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (sending.current) return;
    sending.current = true;
    const body = new URLSearchParams();
    new FormData(event.currentTarget).forEach((value, key) => body.append(key, String(value)));
    setBusy(true);
    setFailure({ code: undefined, wait: null });
    try {
      const response = await fetch('/actions/ask', {
        method: 'POST', credentials: 'same-origin', redirect: 'error', headers: { Accept: 'application/json' }, body,
      });
      const reply = record(await response.json());
      const id = positiveInteger(reply?.id);
      if (response.status === 201 && id) {
        // A full load, so a screen reader announces the page after the wait.
        if (mounted.current) window.location.replace(`/ask/${id}`);
        return;
      }
      const code = response.status === 413 ? 'question_too_long' : reply?.code;
      if (typeof code !== 'string' || !askProblem(code)) throw new Error();
      setFailure({ code, wait: waitFrom(String(reply?.wait)) });
    } catch {
      setFailure({ code: 'disconnected', wait: null });
    }
    sending.current = false;
    setBusy(false);
  }

  function invalid(field: string) {
    return problem?.field === field ? { 'aria-invalid': true, 'aria-describedby': 'ask-error' } : {};
  }

  return (
    <form method="post" action="/actions/ask" target="_blank" rel="noopener" onSubmit={submit}
      aria-label="Ask a question" data-interactive={interactive || undefined} className="mt-4 max-w-3xl space-y-3">
      {problem ? (
        <div id="ask-error" tabIndex={-1}>
          <Alert>
            {problem.message}{' '}
            {failure.code === 'disconnected' ? <a href={earlier} className={LINK} target="_blank" rel="noopener">Check earlier questions in another tab</a> : null}
            {failure.code === 'expired' ? <a href="/login" target="_blank" rel="noopener" className={LINK}>Sign in in another tab</a> : null}
            <noscript> Your question and filters are still in the original tab.</noscript>
          </Alert>
        </div>
      ) : null}
      <label className="block">
        Question
        <textarea id="question" name="question" rows={3} required autoComplete="off" readOnly={busy}
          {...invalid('question')} className={FIELD} />
      </label>
      <p className="text-sm text-slate-700">
        Names are masked before the question is stored. For counts, use the <Link href="/themes" prefetch={false} className={LINK}>theme board</Link>.
      </p>
      <fieldset id="filters" tabIndex={-1} disabled={busy} {...invalid('filters')} className="min-w-0">
        <legend className="font-medium">Filters</legend>
        {form.theme ? (
          <p>Theme <bdi>{themeName ?? form.theme}</bdi>{form.themeSentiment ? ` (${form.themeSentiment})` : null}
            <input type="hidden" name="theme" value={form.theme} />
            {form.themeSentiment ? <input type="hidden" name="theme_sentiment" value={form.themeSentiment} /> : null}
          </p>
        ) : null}
        {form.import ? <p>Import {form.import}</p> : null}
        {form.labels.map(([name, value]) => <p key={name}><bdi>{name}</bdi> = <bdi>{value}</bdi></p>)}
        <div className="mt-2 grid gap-3 sm:grid-cols-3">
          <FilterFields form={form} sources={sources} workspace={workspace} />
          <a className={`${LINK} self-end py-2`} href={`/ask?workspace=${workspace}`}>Clear the filter</a>
        </div>
        <p className="mt-2 text-sm">To use a theme, import or label, follow its link to <Link href="/comments" prefetch={false} className={LINK}>comments</Link> and choose “Ask with these filters”.</p>
      </fieldset>
      <noscript>The result opens in a new tab. Allow up to five minutes. If the connection ends, check earlier questions before asking again.</noscript>
      <div className="flex flex-wrap items-center gap-3">
        <button type="submit" className={`${BUTTON} disabled:opacity-50`} disabled={busy}>Ask</button>
        <p role="status">{busy ? 'Looking for an answer. This can take four minutes. Allow up to five.' : ''}</p>
      </div>
    </form>
  );
}
