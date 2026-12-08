import Link from 'next/link';
import { MaskedText } from '@/components/MaskedText';
import { Alert, LINK } from '@/components/Notice';
import { NO_FILTER, commentsAddress } from '@/lib/comment-shapes';
import { readComment } from '@/lib/comments';
import { NO_SUCH, readSource } from '@/lib/imports';
import { idOf, pageCaller, unavailableText } from '@/lib/page';

const MISSING = 'This comment does not exist.';

export default async function CommentPage({ params }: { params: Promise<{ comment: string }> }) {
  const page = await pageCaller();
  if (!page) return null;
  const commentId = idOf((await params).comment);
  const found = commentId === null ? NO_SUCH : await readComment(page.caller, commentId);

  const back = (
    <p className="text-sm">
      <Link href={commentsAddress(page.caller.workspaceId, NO_FILTER)} prefetch={false} className={LINK}>
        All comments
      </Link>
    </p>
  );

  if (found.kind !== 'ok') {
    return (
      <>
        {back}
        <h1 className="mt-2 text-2xl font-semibold">Comment</h1>
        <Alert testId="service-problem">{unavailableText(found, MISSING)}</Alert>
      </>
    );
  }

  const comment = found.value;
  const source = await readSource(page.caller, comment.sourceId);
  const sourceName = source.kind === 'ok' ? source.value.name : `Source ${comment.sourceId}`;

  return (
    <>
      {back}
      <h1 className="mt-2 text-2xl font-semibold">Comment</h1>
      <blockquote data-testid="comment-text" className="mt-4 max-w-3xl rounded border border-slate-300 bg-white p-4">
        <MaskedText text={comment.maskedText} spans={comment.spans} />
      </blockquote>
      <p className="mt-2 max-w-xl text-sm text-slate-700">A masked part is shown as its label; the original is not kept.</p>
      <dl data-testid="comment-details" className="mt-4 grid max-w-xl grid-cols-[auto_1fr] gap-x-6 gap-y-2 text-sm">
        <dt className="text-slate-700">Source</dt>
        <dd>
          <Link href={commentsAddress(page.caller.workspaceId, { ...NO_FILTER, source: comment.sourceId })} prefetch={false} data-testid="comment-source" className={LINK}>
            {sourceName}
          </Link>
        </dd>
        <dt className="text-slate-700">Import</dt>
        <dd>
          {comment.importId !== null ? (
            <Link href={`/imports/${comment.importId}`} prefetch={false} data-testid="comment-import" className={LINK}>
              The import that added it
            </Link>
          ) : (
            'Not known'
          )}
        </dd>
        <dt className="text-slate-700">Date</dt>
        <dd data-testid="comment-date">{comment.commentedAt ?? 'No date'}</dd>
        <dt className="text-slate-700">Rating</dt>
        <dd data-testid="comment-rating">{comment.rating ?? 'None'}</dd>
        <dt className="text-slate-700">Language</dt>
        <dd>{comment.language ?? 'Not known'}</dd>
        <dt className="text-slate-700">Labels</dt>
        <dd data-testid="comment-labels">
          {comment.labels.length === 0 ? (
            'None'
          ) : (
            <ul className="flex flex-wrap gap-3">
              {comment.labels.map(([column, value]) => (
                <li key={column}>
                  <Link href={commentsAddress(page.caller.workspaceId, { ...NO_FILTER, labels: [[column, value]] })} prefetch={false} className={LINK}>
                    {column}: {value}
                  </Link>
                </li>
              ))}
            </ul>
          )}
        </dd>
      </dl>
    </>
  );
}
