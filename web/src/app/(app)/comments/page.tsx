import Link from 'next/link';
import { headers } from 'next/headers';
import { redirect } from 'next/navigation';
import { MaskedText } from '@/components/MaskedText';
import { Alert, BUTTON, FIELD, LINK } from '@/components/Notice';
import { NO_FILTER, commentsAddress, isFiltered, type CommentFilter } from '@/lib/comment-shapes';
import { readTheme } from '@/lib/themes';
import { readComments } from '@/lib/comments';
import { listSources } from '@/lib/imports';
import { OTHER_WORKSPACE_TEXT } from '@/lib/messages';
import { pageCaller, unavailableText } from '@/lib/page';
import { REQUEST_QUERY_HEADER, forCurrentWorkspace, withoutWorkspace, workspaceOf } from '@/lib/request-query';
import { formOf, sentForm } from '@/lib/sent-filter';

// The filter with one part changed, for the links that narrow or widen it.
function changed(filter: CommentFilter, change: Partial<CommentFilter>): CommentFilter {
  return { ...filter, ...change };
}

function withLabel(filter: CommentFilter, column: string, value: string): CommentFilter {
  return changed(filter, { labels: [...filter.labels.filter(([name]) => name !== column), [column, value]] });
}

// The site reads the workspace of the address and nothing else of it: the API reads the rest and says what it applied.
export default async function CommentsPage() {
  const page = await pageCaller();
  if (!page) return null;
  const query = (await headers()).get(REQUEST_QUERY_HEADER) ?? '';
  const active = page.caller.workspaceId;
  const workspace = workspaceOf(query);
  const rest = withoutWorkspace(query);

  // An address without a workspace is the active one's list, written so that a copy of it says so.
  if (workspace.kind === 'absent') redirect(`/comments?workspace=${active}${rest === '' ? '' : `&${rest}`}`);
  if (workspace.kind === 'unreadable') {
    return (
      <>
        <h1 className="text-2xl font-semibold">Comments</h1>
        <Alert testId="filter-problem">The workspace in the address is not one.</Alert>
      </>
    );
  }
  if (workspace.id !== active) {
    // The list of another workspace: never the rows of the one signed in to under its address.
    const here = forCurrentWorkspace(query);
    return (
      <>
        <h1 className="text-2xl font-semibold">Comments</h1>
        <Alert testId="other-workspace">{OTHER_WORKSPACE_TEXT}</Alert>
        <p className="mt-4 flex gap-4">
          <Link href="/workspaces" prefetch={false} className={LINK}>
            Workspaces
          </Link>
          <Link href={`/comments?workspace=${active}${here === '' ? '' : `&${here}`}`} prefetch={false} className={LINK}>
            This filter in the current workspace
          </Link>
        </p>
      </>
    );
  }
  // The address goes to the API as it came; the workspace in it is the API's to ignore.
  const [list, sources] = await Promise.all([readComments(page.caller, query), listSources(page.caller)]);
  const applied = list.kind === 'ok' ? list.value.applied : null;
  const filter = applied?.filter ?? NO_FILTER;
  // After a refusal the form alone is refilled with what was sent, so the refused field can be corrected.
  const form = list.kind === 'invalid' ? sentForm(query) : formOf(filter);
  const refused = new Set(list.kind === 'invalid' ? list.errors.map(({ field }) => field) : []);
  // Only what the API says it did: blank words, for one, are no search.
  const searching = applied?.searched ?? false;
  const theme = typeof filter.theme === 'number' ? await readTheme(page.caller, filter.theme) : null;
  const themeError = theme && theme.kind !== 'ok' ? unavailableText(theme, 'This theme is unavailable.') : null;
  const base = changed(filter, { theme: null, themeSentiment: null });
  const sourceNames = new Map(sources.kind === 'ok' ? sources.value.items.map((source) => [source.id, source.name]) : []);
  const sourceName = (id: number) => sourceNames.get(id) ?? `Source ${id}`;

  return (
    <>
      <h1 className="text-2xl font-semibold">Comments</h1>
      <p className="mt-1 max-w-xl text-sm text-slate-700">
        Comments are stored masked: a masked part is shown as its label, such as [PERSON], and the original is not kept.
      </p>

      <form method="get" action="/comments" role="search" aria-label="Filter comments" className="mt-4 grid max-w-3xl gap-3 sm:grid-cols-3">
        {form.theme ? (
          <div className="sm:col-span-3">
            <p className="font-semibold">
              Theme {form.theme === 'none' ? 'Unassigned' : theme?.kind === 'ok' ? <bdi>{theme.value.name}</bdi> : form.theme}
              {form.themeSentiment ? ` (${form.themeSentiment})` : null}
            </p>
            <p className="text-sm">Remove the theme to search by words. {theme ? 'Underlined passages belong to this theme.' : null}</p>
            <input type="hidden" name="theme" value={form.theme} />
            {form.themeSentiment ? <input type="hidden" name="theme_sentiment" value={form.themeSentiment} /> : null}
            {themeError ? <Alert>{themeError}</Alert> : null}
            {filter.theme ? <Link href={commentsAddress(active, base)} prefetch={false} className={LINK}>Remove theme</Link> : null}
          </div>
        ) : <label className="sm:col-span-3">
          Search words
          <input name="q" type="search" defaultValue={form.q} maxLength={1000} aria-invalid={refused.has('q') || undefined} className={FIELD} />
        </label>}
        <label>
          Source
          <select name="source" defaultValue={form.source} aria-invalid={refused.has('source') || undefined} className={FIELD}>
            <option value="">Every source</option>
            {sources.kind === 'ok'
              ? sources.value.items.map((source) => (
                  <option key={source.id} value={source.id}>
                    {source.name}
                  </option>
                ))
              : null}
            {form.source !== '' && !sourceNames.has(Number(form.source)) ? <option value={form.source}>{sourceName(Number(form.source))}</option> : null}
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
        {/* The workspace, and the parts of the filter the form has no field for, stay in it. */}
        <input type="hidden" name="workspace" value={active} />
        {form.import !== '' ? <input type="hidden" name="import" value={form.import} /> : null}
        {form.labels.map(([column, value], n) => (
          <span key={column} hidden>
            <input type="hidden" name={`label[${n}][name]`} value={column} />
            <input type="hidden" name={`label[${n}][value]`} value={value} />
          </span>
        ))}
        <p className="flex items-end gap-4">
          <button type="submit" className={BUTTON}>
            Show
          </button>
          {isFiltered(filter) || list.kind === 'invalid' ? (
            <Link href={commentsAddress(active, NO_FILTER)} prefetch={false} className={LINK}>
              Clear the filter
            </Link>
          ) : null}
        </p>
      </form>

      {applied && !searching ? (
        <Link href={commentsAddress(active, base).replace('/comments?', '/themes?')} prefetch={false} className={LINK}>Back to theme board</Link>
      ) : null}
      {filter.import !== null || filter.labels.length > 0 ? (
        <ul data-testid="active-filters" className="mt-3 flex flex-wrap gap-3 text-sm">
          {applied && !searching ? (
        <Link href={commentsAddress(active, base).replace('/comments?', '/themes?')} prefetch={false} className={LINK}>Back to theme board</Link>
      ) : null}
      {filter.import !== null ? (
            <li>
              Import {filter.import} (
              <Link href={commentsAddress(active, changed(filter, { import: null }))} prefetch={false} className={LINK}>
                remove
              </Link>
              )
            </li>
          ) : null}
          {filter.labels.map(([column, value]) => (
            <li key={column}>
              {column}: {value} (
              <Link href={commentsAddress(active, changed(filter, { labels: filter.labels.filter(([name]) => name !== column) }))} prefetch={false} className={LINK}>
                remove
              </Link>
              )
            </li>
          ))}
        </ul>
      ) : null}

      {list.kind === 'invalid' ? (
        <Alert testId="filter-problem">
          {list.errors.length === 0
            ? 'The filter in the address cannot be read.'
            : list.errors.map(({ field, message }) => (
                <span key={field} data-field={field} className="block">
                  {message}
                </span>
              ))}
        </Alert>
      ) : list.kind !== 'ok' ? (
        <Alert testId="service-problem">{unavailableText(list, 'There are no comments here.')}</Alert>
      ) : (
        <>
          <p className="mt-6">
            {/* The count is the API's, from the same filter as the list, and links to that list. */}
            <Link href={commentsAddress(active, filter)} prefetch={false} data-testid="comments-total" className={`${LINK} text-xl font-semibold`}>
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
                    <MaskedText text={comment.maskedText} spans={comment.spans} ranges={comment.ranges} />
                  </p>
                  <p className="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-sm text-slate-700">
                    <span>{comment.commentedAt ?? 'No date'}</span>
                    <Link href={commentsAddress(active, changed(filter, { source: comment.sourceId }))} prefetch={false} className={LINK}>
                      {sourceName(comment.sourceId)}
                    </Link>
                    {comment.rating !== null ? (
                      <Link href={commentsAddress(active, changed(filter, { rating: comment.rating }))} prefetch={false} className={LINK}>
                        Rating {comment.rating}
                      </Link>
                    ) : null}
                    {comment.language ? (
                      <Link href={commentsAddress(active, changed(filter, { language: comment.language }))} prefetch={false} className={LINK}>
                        Language {comment.language}
                      </Link>
                    ) : null}
                    {comment.labels.map(([column, value]) => (
                      <Link key={column} href={commentsAddress(active, withLabel(filter, column, value))} prefetch={false} data-label-column={column} className={LINK}>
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
          {list.value.applied.cursor ? (
            <p className="mt-4">
              <Link href={commentsAddress(active, filter, list.value.applied.cursor)} prefetch={false} rel="next" className={LINK}>
                Next comments
              </Link>
            </p>
          ) : null}
        </>
      )}
    </>
  );
}
