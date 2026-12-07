import Link from 'next/link';
import { Alert, BUTTON, LINK } from '@/components/Notice';
import { NO_SUCH, readSource } from '@/lib/imports';
import { FORBIDDEN_TEXT, UPLOAD_PROBLEMS, formProblem } from '@/lib/messages';
import { first, idOf, pageCaller, unavailableText, type Params } from '@/lib/page';

export default async function UploadPage({ params, searchParams }: { params: Promise<{ source: string }>; searchParams: Promise<Params> }) {
  const page = await pageCaller();
  if (!page) return null;
  const sourceId = idOf((await params).source);
  const query = await searchParams;
  const code = first(query.error);
  const problem = formProblem(UPLOAD_PROBLEMS, code, first(query.wait));
  const aboutFile = code === 'file' || code === 'too-large' || code === 'columns' || code === 'names' || code === 'json' || code === 'delimiter';

  const source = sourceId === null ? NO_SUCH : await readSource(page.caller, sourceId);

  if (source.kind !== 'ok') {
    return (
      <>
        <h1 className="text-2xl font-semibold">Upload a file</h1>
        <Alert testId="service-problem">{unavailableText(source, 'This source does not exist.')}</Alert>
      </>
    );
  }

  const { id, name, mapping } = source.value;

  return (
    <>
      <p className="text-sm">
        <Link href={`/sources/${id}`} prefetch={false} className={LINK}>
          {name}
        </Link>
      </p>
      <h1 className="mt-2 text-2xl font-semibold">Upload a file</h1>
      <p className="mt-2 max-w-xl text-sm text-slate-700">
        One CSV file, or one JSON file: an array of objects, or one object per line. After the upload you choose which column holds the comment
        text{mapping ? '; the columns chosen last time are offered again' : ''}. Only the columns you choose are kept. Column names are kept and
        shown as they are, so a file whose first row is already a comment must be uploaded with the box below unticked. The name of the file is
        not kept.
      </p>
      {problem && !aboutFile ? <Alert>{problem}</Alert> : null}
      {page.canEdit ? (
        <form method="post" action={`/actions/upload/${id}`} encType="multipart/form-data" aria-label="Upload a file" className="mt-6 max-w-sm space-y-4">
          <div>
            <label htmlFor="file" className="block text-sm font-medium">
              File
            </label>
            <input
              id="file"
              name="file"
              type="file"
              required
              autoFocus={aboutFile}
              aria-invalid={aboutFile ? true : undefined}
              aria-describedby={aboutFile ? 'file-error' : undefined}
              className="mt-1 block w-full text-sm"
            />
            {aboutFile && problem ? (
              <p id="file-error" role="alert" className="mt-1 text-sm text-red-800">
                {problem}
              </p>
            ) : null}
          </div>
          <div>
            {/* Without the tick the browser sends the first value alone; with it the second, which the API takes. */}
            <input type="hidden" name="has_header" value="0" />
            <label className="flex items-start gap-2">
              <input type="checkbox" name="has_header" value="1" defaultChecked aria-describedby="has-header-hint" className="mt-1" />
              <span>The first row holds the column names</span>
            </label>
            <p id="has-header-hint" className="mt-1 text-sm text-slate-700">
              For a CSV file. Untick it when the first row is already a comment: the columns are then called column_1, column_2 and so on, and
              nothing of the first row is kept as a name.
            </p>
          </div>
          <button type="submit" className={BUTTON}>
            Upload
          </button>
        </form>
      ) : (
        <Alert testId="not-allowed">{FORBIDDEN_TEXT}</Alert>
      )}
    </>
  );
}
