'use client';

import { useEffect, useState, useSyncExternalStore, type FormEvent } from 'react';
import { Source } from './Evidence';
import { Alert, BUTTON, FIELD, Info, LINK } from './Notice';
import { LABELS, LIMITS, type Problem } from '@/lib/draft';
import { KINDS, publicInvestigation, type Draft } from '@/lib/investigation-shapes';
import { UNREACHABLE_TEXT } from '@/lib/messages';

const subscribe = () => () => {};
const button = `${BUTTON} disabled:opacity-50`;
const actions = { approve: 'Approve', reject: 'Reject' };

function fields(draft: Draft) {
  const { type, text, changed, cause_guess } = draft;
  const rows = draft.evidence.map((item) => ({ comment_id: String(item.comment_id), quote: item.quote ?? '', drop: item.deleted }));
  return { type, text, changed, cause_guess, rows: [...rows, { comment_id: '', quote: '', drop: false }] };
}

export function DraftForm({ id, initial }: { id: number; initial: Draft }) {
  const [saved, setSaved] = useState(initial);
  const [values, setValues] = useState(() => fields(initial));
  const [problem, setProblem] = useState<Problem | null>(null);
  const [notice, setNotice] = useState('');
  const [confirmed, setConfirmed] = useState('');
  const [busy, setBusy] = useState(false);
  const interactive = useSyncExternalStore(subscribe, () => true, () => false);
  const dirty = JSON.stringify(values) !== JSON.stringify(fields(saved));
  const base = `/actions/investigations/${id}`;
  const newRow = saved.evidence.length;

  useEffect(() => {
    if (problem) document.getElementById(problem.field ?? 'draft-error')?.focus();
    else if (notice) document.getElementById('draft-saved')?.focus();
  }, [problem, notice]);

  useEffect(() => {
    if (!dirty) return;
    const warn = (event: BeforeUnloadEvent) => event.preventDefault();
    // A link inside the site swaps the page without unloading it, so it is followed as a full load that asks first.
    const follow = (event: MouseEvent) => {
      const link = event.target instanceof Element ? event.target.closest('a') : null;
      if (!link || link.target || event.button || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || (link.hash && link.pathname === window.location.pathname)) return;
      event.preventDefault();
      window.location.assign(link.href);
    };
    window.addEventListener('beforeunload', warn);
    window.addEventListener('click', follow, true);
    return () => {
      window.removeEventListener('beforeunload', warn);
      window.removeEventListener('click', follow, true);
    };
  }, [dirty]);

  function update(part: Partial<typeof values>) {
    setValues({ ...values, ...part });
    setConfirmed('');
    setNotice('');
    setProblem(null);
  }

  function updateRow(index: number, part: Partial<typeof values.rows[number]>) {
    update({ rows: values.rows.map((row, i) => i === index ? { ...row, ...part } : row) });
  }

  function control(field: string) {
    const invalid = problem?.field === field;
    return { id: field, name: field, 'aria-invalid': invalid || undefined, 'aria-describedby': invalid ? 'draft-error' : undefined };
  }

  async function send(action: string) {
    if (busy || (action !== 'draft' && (dirty || confirmed !== action))) return;
    setBusy(true);
    setProblem(null);
    setNotice('');
    const { rows, ...brief } = values;
    const kept = rows.flatMap((row, i) => row.drop || (i === newRow && !row.comment_id && !row.quote) ? [] : [i]);
    // A text box turns the line ends of a stored quote into plain ones, and the quote has to match exactly.
    const exact = (i: number) => saved.evidence[i]?.quote?.includes('\r\n') ? rows[i].quote.replace(/\r?\n/g, '\r\n') : rows[i].quote;
    const evidence = kept.map((i) => ({ comment_id: rows[i].comment_id, quote: exact(i) }));
    const body = action === 'draft' ? { ...brief, evidence, revision: saved.revision } : { revision: saved.revision, confirm: 'yes' };
    try {
      const response = await fetch(`${base}/${action}`, {
        method: 'POST', credentials: 'same-origin', redirect: 'error',
        headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body),
      });
      const answer = await response.json();
      if (!response.ok) {
        const error: Problem = answer;
        if (typeof error.message !== 'string') throw new Error();
        if (error.index !== undefined) {
          const index = kept[error.index];
          if (index === undefined) throw new Error();
          setProblem({ field: `${error.field}-${index}`, message: `Evidence row ${index + 1}. ${error.message}` });
        } else setProblem(error);
        return;
      }
      const run = publicInvestigation(answer.data, id);
      if (!run?.draft) throw new Error();
      if (action !== 'draft') {
        window.location.reload();
        return;
      }
      const stored = run.draft;
      const masked = stored.changed !== brief.changed || stored.cause_guess !== brief.cause_guess || stored.text !== brief.text;
      setSaved(stored);
      setValues(fields(stored));
      setNotice(masked ? 'Saved. Masking changed the text. Check the saved draft below.' : 'Draft saved.');
    } catch {
      setProblem({ message: UNREACHABLE_TEXT });
    } finally {
      setBusy(false);
      setConfirmed('');
    }
  }

  function save(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (dirty) void send('draft');
  }

  return (
    <>
      <h2 className="mt-6 text-lg font-semibold">Draft</h2>
      <p className="my-2">Check the dates and claims against the evidence before approving.</p>
      <noscript>Turn on JavaScript to edit or decide on this draft.</noscript>
      {notice ? <div id="draft-saved" tabIndex={-1}><Info>{notice}</Info></div> : null}
      {problem ? (
        <div id="draft-error" tabIndex={-1}>
          <Alert>
            {problem.message}{' '}
            {problem.current ? <a href={`/investigations/${id}`} className={LINK} target="_blank" rel="noopener">Open the latest draft in another tab</a> : null}
            {problem.expired ? <a href="/login" className={LINK} target="_blank" rel="noopener">Sign in in another tab</a> : null}
            {problem.queue ? <a href="/investigations" className={LINK} target="_blank" rel="noopener">Open the queue in another tab</a> : null}
          </Alert>
        </div>
      ) : null}
      <form method="post" action={`${base}/draft`} onSubmit={save} aria-label="Edit draft">
        <fieldset disabled={busy || !interactive} className="min-w-0 space-y-3">
          {(['changed', 'cause_guess'] as const).map((field) => (
            <label key={field} className="block">
              {LABELS[field]} (one line, up to {LIMITS[field]} characters)
              <textarea {...control(field)} rows={3} className={FIELD} value={values[field]} onChange={(e) => update({ [field]: e.target.value })} />
            </label>
          ))}
          <label className="block">
            {LABELS.type}
            <select {...control('type')} className={FIELD} value={values.type} onChange={(e) => update({ type: e.target.value as Draft['type'] })}>
              {Object.entries(KINDS).map(([key, label]) => <option key={key} value={key}>{label}</option>)}
            </select>
          </label>
          <label className="block">
            {LABELS.text} (up to 1,200 characters)
            <textarea {...control('text')} className={FIELD} rows={6} value={values.text} onChange={(e) => update({ text: e.target.value })} />
          </label>
          <h2 className="text-lg font-semibold">Evidence</h2>
          <fieldset {...control('evidence')} tabIndex={-1} className="min-w-0">
            <legend>Keep two to six exact quotes from at least two comments. Each quote can have up to 200 characters.</legend>
            {saved.lost_evidence ? <p>No evidence remains for this draft.</p> : null}
            {values.rows.map((row, index) => {
              const item = saved.evidence[index];
              return (
                <div key={index} className="mt-3 space-y-2 border-t border-slate-300 pt-3">
                  {item ? <Source item={item} /> : (
                    <label className="block">Add a comment from this theme by ID
                      <input {...control(`comment-${index}`)} inputMode="numeric" value={row.comment_id} className={FIELD}
                        onChange={(e) => updateRow(index, { comment_id: e.target.value })} />
                    </label>
                  )}
                  {!item?.deleted ? (
                    <label className="block">
                      Quote {index + 1}{!item ? ' (optional new comment)' : ''}
                      <textarea {...control(`quote-${index}`)} className={FIELD} rows={2} disabled={row.drop}
                        value={row.quote} onChange={(e) => updateRow(index, { quote: e.target.value })} />
                    </label>
                  ) : null}
                  {item && !item.deleted ? <label className="block">
                    <input type="checkbox" checked={row.drop} onChange={(e) => updateRow(index, { drop: e.target.checked })} /> Drop row {index + 1}
                  </label> : null}
                </div>
              );
            })}
          </fieldset>
          <button type="submit" className={button} disabled={!dirty}>Save</button>
          {dirty ? <p role="status">You have unsaved changes. Save them before approving or rejecting.</p> : null}
          <h2 className="text-lg font-semibold">Decide on the saved draft</h2>
          {Object.entries(actions).map(([action, label]) => (
            <div key={action} className="flex flex-wrap items-center justify-between gap-2">
              <label>
                <input type="checkbox" checked={confirmed === action} disabled={dirty}
                  onChange={(e) => setConfirmed(e.target.checked ? action : '')} /> Yes, {action} this draft
              </label>
              <button type="button" className={button} disabled={dirty || confirmed !== action} onClick={() => send(action)}>{label}</button>
            </div>
          ))}
        </fieldset>
      </form>
    </>
  );
}
