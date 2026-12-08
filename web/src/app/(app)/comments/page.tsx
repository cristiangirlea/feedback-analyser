import Link from 'next/link';
import { MaskedText } from '@/components/MaskedText';
import { Alert, BUTTON, FIELD, LINK } from '@/components/Notice';
import { commentsAddress, filterFromAddress, isFiltered, unreadableField, type CommentFilter } from '@/lib/comment-shapes';
import { readComments, type FilterField } from '@/lib/comments';
import { listSources } from '@/lib/imports';
import { first, pageCaller, unavailableText, type Params } from '@/lib/page';

const FIELD_TEXT: Record<FilterField, string> = {
  q: 'The search words cannot be searched for: keep them under 1,000 characters of plain text.',
  source: 'The source in the address is not one.',
  import: 'The import in the address is not one.',
  from: 'The start of the period is not a date.',
  to: 'The end of the period is not a date, or it is before the start.',
  rating: 'The rating is not a whole number.',
  language: 'The language is not a language code.',
  label: 'The label filters cannot be read: at most five, each a column and a value.',
  cursor: 'The page in the address is not one this list gave out. Start again from the first page.',
  per_page: 'The page size in the address is not one this list takes.',
};

// The filter with one part changed, for the links that narrow or widen it.
function changed(filter: CommentFilter, change: Partial<CommentFilter>): CommentFilter {
  return { ...filter, ...change };
}

function withLabel(filter: CommentFilter, column: string, value: string): CommentFilter {
  return changed(filter, { labels: [...filter.labels.filter(([name]) => name !== column), [column, value]] });
}

export default async function CommentsPage({ searchParams }: { searchParams: Promise<Params> }) {
  const page = await pageCaller();
  if (!page) return null;
  const query = await searchParams;
  const filter = filterFromAddress(query);
  const cursor = first(query.cursor) ?? null;

  // A part of the address that cannot be read is said, never dropped: the list would not be the one the address names.
  const unreadable = unreadableField(query);
  const [list, sources] = await Promise.all([
    unreadable !== null ? ({ kind: 'invalid', field: unreadable } as const) : readComments(page.caller, filter, cursor),
    listSources(page.caller),
  ]);
  const sourceNames = new Map(sources.kind === 'ok' ? sources.value.items.map((source) => [source.id, source.name]) : []);
  const sourceName = (id: number) => sourceNames.get(id) ?? `Source ${id}`;
  const searching = filter.q !== null;

  return (
    <>
      <h1 className="text-2xl font-semibold">Comments</h1>
      <p className="mt-1 max-w-xl text-sm text-slate-700">
        Comments are stored masked: a masked part is shown as its label, such as [PERSON], and the original is not kept.
      </p>

      <form method="get" action="/comments" role="search" aria-label="Filter comments" className="mt-4 grid max-w-3xl gap-3 sm:grid-cols-3">
        <label className="sm:col-span-3">
          Search words
          <input name="q" type="search" defaultValue={filter.q ?? ''} maxLength={1000} className={FIELD} />
        </label>
        <label>
          Source
          <select name="source" defaultValue={filter.source === null ? '' : String(filter.source)} className={FIELD}>
            <option value="">Every source</option>
            {sources.kind === 'ok'
              ? sources.value.items.map((source) => (
                  <option key={source.id} value={source.id}>
                    {source.name}
                  </option>
                ))
              : null}
            {filter.source !== null && !sourceNames.has(filter.source) ? <option value={filter.source}>{sourceName(filter.source)}</option> : null}
          </select>
        </label>
        <label>
          From
          <input name="from" type="date" defaultValue={filter.from ?? ''} className={FIELD} />
        </label>
        <label>
          To
          <input name="to" type="date" defaultValue={filter.to ?? ''} className={FIELD} />
        </label>
        <label>
          Rating
          <input name="rating" type="number" step={1} defaultValue={filter.rating ?? ''} className={FIELD} />
        </label>
        <label>
          Language
          <input name="language" defaultValue={filter.language ?? ''} maxLength={35} className={FIELD} />
        </label>
        {/* The parts of the filter the form has no field for stay in it. */}
        {filter.import !== null ? <input type="hidden" name="import" value={filter.import} /> : null}
        {filter.labels.map(([column, value]) => (
          <input key={column} type="hidden" name={`label[${column}]`} value={value} />
        ))}
        <p className="flex items-end gap-4">
          <button type="submit" className={BUTTON}>
            Show
          </button>
          {isFiltered(filter) ? (
            <Link href="/comments" prefetch={false} className={LINK}>
              Clear the filter
            </Link>
          ) : null}
        </p>
      </form>

      {filter.import !== null || filter.labels.length > 0 ? (
        <ul data-testid="active-filters" className="mt-3 flex flex-wrap gap-3 text-sm">
          {filter.import !== null ? (
            <li>
              Import {filter.import} (
              <Link href={commentsAddress(changed(filter, { import: null }))} prefetch={false} className={LINK}>
                remove
              </Link>
              )
            </li>
          ) : null}
          {filter.labels.map(([column, value]) => (
            <li key={column}>
              {column}: {value} (
              <Link href={commentsAddress(changed(filter, { labels: filter.labels.filter(([name]) => name !== column) }))} prefetch={false} className={LINK}>
                remove
              </Link>
              )
            </li>
          ))}
        </ul>
      ) : null}

      {list.kind === 'invalid' ? (
        <Alert testId="filter-problem">{list.field ? FIELD_TEXT[list.field] : 'The filter in the address cannot be read.'}</Alert>
      ) : list.kind !== 'ok' ? (
        <Alert testId="service-problem">{unavailableText(list, 'There are no comments here.')}</Alert>
      ) : (
        <>
          <p className="mt-6">
            {/* The count is the API's, from the same filter as the list, and links to that list. */}
            <Link href={commentsAddress(filter)} prefetch={false} data-testid="comments-total" className={`${LINK} text-xl font-semibold`}>
              {list.value.total}
            </Link>{' '}
            {searching
              ? list.value.total === 1
                ? 'comment matches the search words in this filter'
                : 'comments match the search words in this filter'
              : list.value.total === 1
                ? 'comment in this filter'
                : 'comments in this filter'}
            {searching ? ', best match first' : ''}.
          </p>
          {searching && list.value.limited ? (
            <p data-testid="search-limited" className="mt-1 text-sm text-slate-700">
              A search lists the best 100 matches at most; narrow the filter to see others.
            </p>
          ) : null}
          {list.value.comments.length === 0 ? (
            <p data-testid="no-comments" className="mt-4">
              {searching && list.value.outcome === 'empty_query'
                ? 'The search words are all too common to search for. Try more particular words.'
                : isFiltered(filter)
                  ? 'No comment matches this filter.'
                  : 'No comments are stored in this workspace yet. They are stored once an import has been read and masked.'}
            </p>
          ) : (
            <ol data-testid="comments" className="mt-4 space-y-4">
              {list.value.comments.map((comment) => (
                <li key={comment.id} data-comment={comment.id} className="rounded border border-slate-300 bg-white p-4">
                  <p>
                    <MaskedText text={comment.maskedText} spans={comment.spans} />
                  </p>
                  <p className="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-sm text-slate-700">
                    <span>{comment.commentedAt ?? 'No date'}</span>
                    <Link href={commentsAddress(changed(filter, { source: comment.sourceId }))} prefetch={false} className={LINK}>
                      {sourceName(comment.sourceId)}
                    </Link>
                    {comment.rating !== null ? (
                      <Link href={commentsAddress(changed(filter, { rating: comment.rating }))} prefetch={false} className={LINK}>
                        Rating {comment.rating}
                      </Link>
                    ) : null}
                    {comment.language ? (
                      <Link href={commentsAddress(changed(filter, { language: comment.language }))} prefetch={false} className={LINK}>
                        Language {comment.language}
                      </Link>
                    ) : null}
                    {comment.labels.map(([column, value]) => (
                      <Link key={column} href={commentsAddress(withLabel(filter, column, value))} prefetch={false} data-label-column={column} className={LINK}>
                        {column}: {value}
                      </Link>
                    ))}
                    <Link href={`/comments/${comment.id}`} prefetch={false} className={LINK}>
                      Open
                    </Link>
                  </p>
                </li>
              ))}
            </ol>
          )}
          {list.value.next ? (
            <p className="mt-4">
              <Link href={commentsAddress(filter, list.value.next)} prefetch={false} rel="next" className={LINK}>
                Next comments
              </Link>
            </p>
          ) : null}
        </>
      )}
    </>
  );
}
