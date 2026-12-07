import Link from 'next/link';
import { Alert, BUTTON, FIELD, Info, LINK } from '@/components/Notice';
import { listSources } from '@/lib/imports';
import { SOURCE_PROBLEMS, formProblem } from '@/lib/messages';
import { first, pageCaller, unavailableText, type Params } from '@/lib/page';

const NOTICES: Record<string, string> = {
  created: 'The source was created.',
  deleted: 'The source was deleted, with its imports and everything that came from them.',
};

export default async function SourcesPage({ searchParams }: { searchParams: Promise<Params> }) {
  const page = await pageCaller();
  if (!page) return null;
  const params = await searchParams;
  const code = first(params.error);
  const problem = formProblem(SOURCE_PROBLEMS, code, first(params.wait));
  const aboutName = code === 'name';
  const notice = NOTICES[first(params.notice) ?? ''];

  const list = await listSources(page.caller);

  return (
    <>
      <h1 className="text-2xl font-semibold">Sources</h1>
      <p className="mt-2 max-w-xl text-sm text-slate-700">
        A source is where comments come from, such as a survey or a support desk. Files are uploaded to a source.
      </p>
      {notice ? <Info>{notice}</Info> : null}
      {problem && !aboutName ? <Alert>{problem}</Alert> : null}

      {list.kind !== 'ok' ? (
        <Alert testId="service-problem">{unavailableText(list, 'The sources cannot be listed.')}</Alert>
      ) : list.value.items.length === 0 ? (
        <p data-testid="no-sources" className="mt-6">
          This workspace has no source yet.
        </p>
      ) : (
        <>
          <ul data-testid="sources" className="mt-6 max-w-xl divide-y divide-slate-300 border-y border-slate-300">
            {list.value.items.map((source) => (
              <li key={source.id} className="flex flex-wrap items-center justify-between gap-3 py-3">
                <Link href={`/sources/${source.id}`} prefetch={false} className={`font-medium ${LINK}`}>
                  {source.name}
                </Link>
                {page.canEdit ? (
                  <span className="flex gap-4 text-sm">
                    <Link href={`/sources/${source.id}/upload`} prefetch={false} className={LINK} aria-label={`Upload a file to ${source.name}`}>
                      Upload a file
                    </Link>
                    {page.canDelete ? (
                      <Link href={`/sources/${source.id}/delete`} prefetch={false} className={LINK} aria-label={`Delete ${source.name}`}>
                        Delete
                      </Link>
                    ) : null}
                  </span>
                ) : null}
              </li>
            ))}
          </ul>
          {list.value.more ? (
            <p data-testid="sources-more" className="mt-2 text-sm text-slate-700">
              There are more than {list.value.items.length} sources; only that many are listed here.
            </p>
          ) : null}
        </>
      )}

      {page.canEdit ? (
        <form method="post" action="/actions/sources" aria-label="New source" className="mt-8 max-w-sm space-y-4">
          <h2 className="text-lg font-semibold">New source</h2>
          <div>
            <label htmlFor="name" className="block text-sm font-medium">
              Name
            </label>
            <input
              id="name"
              name="name"
              type="text"
              required
              maxLength={120}
              autoFocus={aboutName}
              aria-invalid={aboutName ? true : undefined}
              aria-describedby={aboutName ? 'name-error' : undefined}
              className={FIELD}
            />
            {aboutName && problem ? (
              <p id="name-error" role="alert" className="mt-1 text-sm text-red-800">
                {problem}
              </p>
            ) : null}
          </div>
          <button type="submit" className={BUTTON}>
            Create source
          </button>
        </form>
      ) : null}
    </>
  );
}
