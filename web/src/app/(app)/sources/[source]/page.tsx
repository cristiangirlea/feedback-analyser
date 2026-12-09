import Link from 'next/link';
import { Alert, LINK } from '@/components/Notice';
import { NO_FILTER, commentsAddress, filterQuery } from '@/lib/comment-shapes';
import { readComments } from '@/lib/comments';
import { sizeText } from '@/lib/import-shapes';
import { NO_SUCH, listImports, readSource } from '@/lib/imports';
import { importStatusText } from '@/lib/messages';
import { idOf, pageCaller, unavailableText } from '@/lib/page';

const MISSING = 'This source does not exist.';

export default async function SourcePage({ params }: { params: Promise<{ source: string }> }) {
  const page = await pageCaller();
  if (!page) return null;
  const sourceId = idOf((await params).source);
  const source = sourceId === null ? NO_SUCH : await readSource(page.caller, sourceId);

  if (source.kind !== 'ok') {
    return (
      <>
        <h1 className="text-2xl font-semibold">Source</h1>
        <Alert testId="service-problem">{unavailableText(source, MISSING)}</Alert>
        <p className="mt-4">
          <Link href="/sources" prefetch={false} className={LINK}>
            All sources
          </Link>
        </p>
      </>
    );
  }

  const { id, name, mapping } = source.value;
  const imports = await listImports(page.caller, id);
  const ofSource = { ...NO_FILTER, source: id };
  const comments = await readComments(page.caller, `${filterQuery(ofSource).toString()}&per_page=1`);

  return (
    <>
      <p className="text-sm">
        <Link href="/sources" prefetch={false} className={LINK}>
          All sources
        </Link>
      </p>
      <h1 className="mt-2 text-2xl font-semibold">{name}</h1>
      <p data-testid="saved-mapping" className="mt-2 max-w-xl text-sm text-slate-700">
        {mapping ? (
          <>
            Comment text is read from the column <span className="font-medium">{mapping.text}</span>.
          </>
        ) : (
          'No columns were chosen for this source yet; they are chosen with its first file.'
        )}
      </p>
      <p className="mt-4">
        {comments.kind === 'ok' ? (
          <>
            {/* The number is the API's, and it opens the rows it counts. */}
            <Link href={commentsAddress(page.caller.workspaceId, ofSource)} prefetch={false} data-testid="source-comments" className={LINK}>
              {comments.value.total}
            </Link>{' '}
            {comments.value.total === 1 ? 'comment is' : 'comments are'} stored from this source.
          </>
        ) : (
          <span data-testid="source-comments-unavailable" className="text-sm text-slate-700">
            The number of comments cannot be shown just now.
          </span>
        )}
      </p>
      {page.canEdit ? (
        <p className="mt-4 flex gap-4">
          <Link href={`/sources/${id}/upload`} prefetch={false} className={LINK}>
            Upload a file
          </Link>
          {page.canDelete ? (
            <Link href={`/sources/${id}/delete`} prefetch={false} className={LINK}>
              Delete this source
            </Link>
          ) : null}
        </p>
      ) : null}

      <h2 className="mt-8 text-lg font-semibold">Imports</h2>
      {imports.kind !== 'ok' ? (
        <Alert testId="service-problem">{unavailableText(imports, MISSING)}</Alert>
      ) : imports.value.items.length === 0 ? (
        <p data-testid="no-imports" className="mt-2">
          No file was uploaded to this source yet.
        </p>
      ) : (
        <>
          <table data-testid="imports" className="mt-2 w-full max-w-3xl border-collapse text-left text-sm">
            <thead>
              <tr className="border-b border-slate-400">
                <th scope="col" className="py-2 pr-4 font-medium">
                  Uploaded
                </th>
                <th scope="col" className="py-2 pr-4 font-medium">
                  File
                </th>
                <th scope="col" className="py-2 pr-4 font-medium">
                  Status
                </th>
                <th scope="col" className="py-2 pr-4 font-medium">
                  New rows
                </th>
                <th scope="col" className="py-2 font-medium">
                  Bad rows
                </th>
              </tr>
            </thead>
            <tbody>
              {imports.value.items.map((item) => (
                <tr key={item.id} className="border-b border-slate-300">
                  <th scope="row" className="py-2 pr-4 font-normal">
                    <Link href={`/imports/${item.id}`} prefetch={false} className={LINK}>
                      {item.uploadedAt ?? `Import ${item.id}`}
                    </Link>
                  </th>
                  <td className="py-2 pr-4">{[item.format ? item.format.toUpperCase() : null, sizeText(item.sizeBytes)].filter(Boolean).join(', ')}</td>
                  <td className="py-2 pr-4">{importStatusText(item.status)}</td>
                  <td className="py-2 pr-4">
                    <Link href={`/imports/${item.id}?show=new`} prefetch={false} className={LINK}>
                      {item.rows.new}
                    </Link>
                  </td>
                  <td className="py-2">
                    <Link href={`/imports/${item.id}?show=rejected`} prefetch={false} className={LINK}>
                      {item.rows.rejected}
                    </Link>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
          {imports.value.more ? (
            <p className="mt-2 text-sm text-slate-700">There are more imports than the {imports.value.items.length} listed here.</p>
          ) : null}
        </>
      )}
    </>
  );
}
