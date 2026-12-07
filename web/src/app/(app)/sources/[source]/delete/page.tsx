import Link from 'next/link';
import { Alert, LINK } from '@/components/Notice';
import { NO_SUCH, readSource } from '@/lib/imports';
import { FORBIDDEN_TEXT, SOURCE_PROBLEMS, formProblem } from '@/lib/messages';
import { first, idOf, pageCaller, unavailableText, type Params } from '@/lib/page';

// The confirmation of a deletion is a page of its own, so it works as the server sends it, with or without script.
export default async function DeleteSourcePage({ params, searchParams }: { params: Promise<{ source: string }>; searchParams: Promise<Params> }) {
  const page = await pageCaller();
  if (!page) return null;
  const sourceId = idOf((await params).source);
  const query = await searchParams;
  const code = first(query.error);
  const problem = formProblem(SOURCE_PROBLEMS, code, first(query.wait));
  const aboutConfirm = code === 'confirm';

  const source = sourceId === null ? NO_SUCH : await readSource(page.caller, sourceId);

  if (source.kind !== 'ok') {
    return (
      <>
        <h1 className="text-2xl font-semibold">Delete a source</h1>
        <Alert testId="service-problem">{unavailableText(source, 'This source does not exist.')}</Alert>
      </>
    );
  }

  const { id, name } = source.value;

  return (
    <>
      <h1 className="text-2xl font-semibold">Delete {name}?</h1>
      <p className="mt-2 max-w-xl">
        Deleting this source also deletes its imports, the list of their rows, the uploaded files that are still kept, and every comment that came
        from it. This cannot be undone.
      </p>
      {problem && !aboutConfirm ? <Alert>{problem}</Alert> : null}
      {page.canDelete ? (
        <form method="post" action={`/actions/sources/${id}/delete`} aria-label="Delete source" className="mt-6 max-w-xl space-y-4">
          <div>
            <label className="flex items-center gap-2">
              <input
                type="checkbox"
                name="confirm"
                value="yes"
                required
                autoFocus={aboutConfirm}
                aria-invalid={aboutConfirm ? true : undefined}
                aria-describedby={aboutConfirm ? 'confirm-error' : undefined}
              />
              <span>Yes, delete this source and everything that came from it</span>
            </label>
            {aboutConfirm && problem ? (
              <p id="confirm-error" role="alert" className="mt-1 text-sm text-red-800">
                {problem}
              </p>
            ) : null}
          </div>
          <p className="flex items-center gap-4">
            <button
              type="submit"
              className="rounded bg-red-800 px-4 py-2 font-medium text-white focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2"
            >
              Delete source
            </button>
            <Link href={`/sources/${id}`} prefetch={false} className={LINK}>
              Keep it
            </Link>
          </p>
        </form>
      ) : (
        <Alert testId="not-allowed">{FORBIDDEN_TEXT}</Alert>
      )}
    </>
  );
}
