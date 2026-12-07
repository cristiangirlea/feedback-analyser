import Link from 'next/link';
import { Alert, BUTTON, FIELD, Info, LINK } from '@/components/Notice';
import { MAX_LABELS, placeOf, type Column } from '@/lib/import-shapes';
import { NO_SUCH, readImport, readPreview, readSource } from '@/lib/imports';
import { FORBIDDEN_TEXT, MAPPING_PROBLEMS, NO_ROWS_SAVED_TEXT, NO_ROWS_TEXT, formProblem } from '@/lib/messages';
import { first, idOf, pageCaller, unavailableText, type Params } from '@/lib/page';

const MISSING = 'This import does not exist.';

// One role of the mapping as a list of the file's columns. A column that would be stored unmasked
// cannot be chosen when its first values look like personal data or free text.
function ColumnChoice(props: { name: string; label: string; hint?: string; columns: Column[]; chosen: string; required?: boolean; unmasked?: boolean; invalid?: boolean }) {
  const { name, label, hint, columns, chosen, required, unmasked, invalid } = props;
  const describedBy = [hint ? `${name}-hint` : '', invalid ? 'mapping-error' : ''].join(' ').trim() || undefined;
  return (
    <div>
      <label htmlFor={name} className="block text-sm font-medium">
        {label}
      </label>
      <select
        id={name}
        name={name}
        required={required}
        defaultValue={chosen}
        autoFocus={invalid}
        aria-invalid={invalid ? true : undefined}
        aria-describedby={describedBy}
        className={FIELD}
      >
        <option value="">{required ? 'Choose a column' : 'None'}</option>
        {columns.map((column, index) => {
          const refused = Boolean(unmasked) && (column.personal || column.freeText);
          return (
            <option key={index} value={index} disabled={refused}>
              {column.name}
              {refused ? ' (looks like personal data or free text)' : ''}
            </option>
          );
        })}
      </select>
      {hint ? (
        <p id={`${name}-hint`} className="mt-1 text-sm text-slate-700">
          {hint}
        </p>
      ) : null}
    </div>
  );
}

export default async function MappingPage({ params, searchParams }: { params: Promise<{ import: string }>; searchParams: Promise<Params> }) {
  const page = await pageCaller();
  if (!page) return null;
  const importId = idOf((await params).import);
  const query = await searchParams;
  const code = first(query.error);
  const problem = formProblem(MAPPING_PROBLEMS, code, first(query.wait));
  const heading = <h1 className="text-2xl font-semibold">Choose the columns</h1>;

  const found = importId === null ? NO_SUCH : await readImport(page.caller, importId);
  if (found.kind !== 'ok') {
    return (
      <>
        {heading}
        <Alert testId="service-problem">{unavailableText(found, MISSING)}</Alert>
      </>
    );
  }
  const { id, sourceId, status } = found.value;
  const report = (
    <p className="mt-4">
      <Link href={`/imports/${id}`} prefetch={false} className={LINK}>
        The report of this import
      </Link>
    </p>
  );

  if (!page.canEdit) {
    return (
      <>
        {heading}
        <Alert testId="not-allowed">{FORBIDDEN_TEXT}</Alert>
        {report}
      </>
    );
  }
  if (status !== 'uploaded') {
    return (
      <>
        {heading}
        <Alert>{MAPPING_PROBLEMS.started}</Alert>
        {report}
      </>
    );
  }

  const [preview, source] = await Promise.all([readPreview(page.caller, id), readSource(page.caller, sourceId)]);
  if (preview.kind !== 'ok') {
    return (
      <>
        {heading}
        <Alert testId="service-problem">{unavailableText(preview, MISSING)}</Alert>
      </>
    );
  }

  const { columns, hasHeader } = preview.value;
  const saved = source.kind === 'ok' ? source.value.mapping : null;
  // No record at all, so no column: nothing to choose from. With columns saved on the source the import can still be started.
  if (columns.length === 0) {
    return (
      <>
        {heading}
        {problem ? <Alert testId="mapping-problem">{problem}</Alert> : null}
        <Info testId="no-rows">{saved ? NO_ROWS_SAVED_TEXT : NO_ROWS_TEXT}</Info>
        {saved ? (
          <form method="post" action={`/actions/imports/${id}/start`} aria-label="Columns" className="mt-6">
            <input type="hidden" name="saved" value="1" />
            <button type="submit" className={BUTTON}>
              Start the import
            </button>
          </form>
        ) : (
          <p className="mt-4">
            <Link href={`/sources/${sourceId}/upload`} prefetch={false} className={LINK}>
              Upload another file
            </Link>
          </p>
        )}
      </>
    );
  }

  const aboutText = code === 'text';
  const aboutForm = problem !== null && !aboutText;

  return (
    <>
      {heading}
      <p className="mt-2 max-w-xl text-sm text-slate-700">
        The columns of the uploaded file{hasHeader ? '' : ', named by their position because its first row holds no column names'}. Only the columns
        chosen here are kept; every other column is dropped while the file is read. The comment text is masked before it is stored. The external
        id and the labels are stored as they are, so they must not hold personal data.
      </p>
      {aboutForm ? <Alert testId="mapping-problem">{problem}</Alert> : null}
      <form method="post" action={`/actions/imports/${id}/start`} aria-label="Columns" className="mt-6 max-w-sm space-y-4">
        <ColumnChoice name="text" label="Comment text" columns={columns} chosen={placeOf(columns, saved?.text)} required invalid={aboutText} />
        {aboutText && problem ? (
          <p id="mapping-error" role="alert" className="mt-1 text-sm text-red-800">
            {problem}
          </p>
        ) : null}
        <ColumnChoice
          name="external_id"
          label="External id"
          hint="The record's id in the system the file came from. Rows with an id already imported are skipped."
          columns={columns}
          chosen={placeOf(columns, saved?.externalId)}
          unmasked
        />
        <ColumnChoice name="date" label="Date" hint="Written as an ISO date, such as 2026-03-01." columns={columns} chosen={placeOf(columns, saved?.date)} />
        <ColumnChoice name="rating" label="Rating" hint="A whole number from 0 to 100." columns={columns} chosen={placeOf(columns, saved?.rating)} />
        <ColumnChoice name="language" label="Language" hint="A language code, such as en." columns={columns} chosen={placeOf(columns, saved?.language)} />
        <fieldset className="space-y-4">
          <legend className="text-sm font-medium">Labels: short categories such as product, channel or country</legend>
          {Array.from({ length: MAX_LABELS }, (_, index) => (
            <ColumnChoice
              key={index}
              name={`label_${index + 1}`}
              label={`Label ${index + 1}`}
              columns={columns}
              chosen={placeOf(columns, saved?.labels[index])}
              unmasked
            />
          ))}
        </fieldset>
        <button type="submit" className={BUTTON}>
          Start the import
        </button>
      </form>
    </>
  );
}
