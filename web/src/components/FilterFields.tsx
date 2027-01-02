import { FIELD } from './Notice';
import type { FilterForm } from '@/lib/sent-filter';

export function FilterFields({ form, sources, workspace, refused = new Set() }: {
  form: FilterForm; sources: { id: number; name: string }[]; workspace: number; refused?: Set<string>;
}) {
  return (
    <>
      <label>
        Source
        <select name="source" defaultValue={form.source} aria-invalid={refused.has('source') || undefined} className={FIELD}>
          <option value="">Every source</option>
          {sources.length
            ? sources.map((source) => (
                <option key={source.id} value={source.id}>
                  {source.name}
                </option>
              ))
            : null}
          {form.source !== '' && !sources.some((s) => s.id === Number(form.source)) ? <option value={form.source}>Source {form.source}</option> : null}
        </select>
      </label>
      <label>
        From
        <input name="from" type="date" defaultValue={form.from} aria-invalid={refused.has('from') || undefined} className={FIELD} />
      </label>
      <label>
        To
        <input name="to" type="date" defaultValue={form.to} aria-invalid={refused.has('to') || undefined} className={FIELD} />
      </label>
      <label>
        Rating
        <input name="rating" type="number" step={1} defaultValue={form.rating} aria-invalid={refused.has('rating') || undefined} className={FIELD} />
      </label>
      <label>
        Language
        <input name="language" defaultValue={form.language} maxLength={35} aria-invalid={refused.has('language') || undefined} className={FIELD} />
      </label>
      <input type="hidden" name="workspace" value={workspace} />
      {form.import !== '' ? <input type="hidden" name="import" value={form.import} /> : null}
      {form.labels.map(([column, value], n) => (
        <span key={column} hidden>
          <input type="hidden" name={`label[${n}][name]`} value={column} />
          <input type="hidden" name={`label[${n}][value]`} value={value} />
        </span>
      ))}
    </>
  );
}
