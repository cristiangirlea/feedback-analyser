import { Alert, BUTTON, LINK } from '@/components/Notice';
import { HEADING, NAME } from '@/components/Theme';
import { RATING_ERRORS } from '@/lib/ask';
import { commentsAddress, type CommentFilter } from '@/lib/comment-shapes';
import { moment } from '@/lib/import-shapes';
import { NO_SUCH, one } from '@/lib/imports';
import { formProblem } from '@/lib/messages';
import { first, idOf, pageCaller, unavailableText, type Params } from '@/lib/page';
import { publicQuestion, type Figure, type Question } from '@/lib/question-shapes';

const reasons = {
  nothing_found: 'The search found no usable comments.',
  below_threshold: 'The closest match was not close enough.',
  no_claims: 'The model could not give an answer supported by the comments.',
};

function Filters({ filter, unmatched }: { filter: CommentFilter; unmatched: boolean }) {
  const values = [
    filter.source && `Source ${filter.source}`, filter.import && `Import ${filter.import}`,
    filter.from && `From ${filter.from}`, filter.to && `To ${filter.to}`,
    filter.rating !== null && `Rating ${filter.rating}`, filter.language && `Language ${filter.language}`,
    filter.theme && `Theme ${filter.theme === 'none' ? 'Unassigned' : filter.theme}`, filter.themeSentiment,
    ...filter.labels.map(([name, value]) => `${name} = ${value}`),
    unmatched && 'An unmatched language or label was not kept',
  ].filter(Boolean);
  return <p className="mt-1 text-sm"><bdi>{values.length ? values.join(' · ') : 'All comments'}</bdi></p>;
}

function Figures({ workspace, question }: { workspace: number; question: Question }) {
  const { cited, read, in_filters } = question.figures;
  function link({ count, query }: Figure, name: string) {
    if (query === null) return count;
    const url = `/comments?workspace=${workspace}${query ? `&${query}` : ''}`;
    return <a href={url} className={LINK} aria-label={`${count} ${name}`}>{count}</a>;
  }
  return (
    <div className="mt-4 space-y-1">
      <p data-testid="figures">
        Cites {link(cited, 'cited')} of {link(read, 'read')} comments read, with {link(in_filters, 'in the filters')} in the filters.
      </p>
      {read.count === 0 && (question.outcome === 'nothing_found' || question.outcome === 'below_threshold')
        ? <p>No match was good enough, so the model was not asked.</p> : null}
      {question.confidence ? <p>Retrieval confidence is {question.confidence}.</p> : null}
    </div>
  );
}

function Citations({ question }: { question: Question }) {
  return (
    <>
      <h2 className={HEADING}>Citations</h2>
      <ol className="divide-y divide-slate-300">
        {question.citations.map((item) => (
          <li key={item.number} id={`citation-${item.number}`} tabIndex={-1} className="py-3 target:bg-amber-100">
            <span className="font-semibold">[{item.number}]</span>{' '}
            {item.deleted ? (item.note ?? 'source deleted') : (
              <>
                <span className="text-sm">
                  {moment(item.date) ?? 'No date'} · <bdi>{item.source_name}</bdi> · {item.rating === null ? 'No rating' : `Rating ${item.rating}`}
                </span>
                <blockquote className="my-1 whitespace-pre-wrap"><bdi>{item.quote}</bdi></blockquote>
                <a className={LINK} href={`/comments/${item.comment_id}`}>Open comment {item.comment_id}</a>
              </>
            )}
          </li>
        ))}
      </ol>
    </>
  );
}

export default async function QuestionPage({ params, searchParams }: {
  params: Promise<{ question: string }>; searchParams: Promise<Params>;
}) {
  const page = await pageCaller();
  if (!page) return null;
  const id = idOf((await params).question);
  const workspace = page.caller.workspaceId;
  const back = <a href={`/ask?workspace=${workspace}#earlier`} className={LINK}>Earlier questions</a>;
  const result = id ? await one(page.caller, `/questions/${id}`, (value) => publicQuestion(value, id)) : NO_SUCH;
  const heading = <h1 className="mt-2 text-2xl font-semibold">Question</h1>;
  if (result.kind !== 'ok') return <>{back}{heading}<Alert>{unavailableText(result, 'This question does not exist.')}</Alert></>;
  const question = result.value;
  const query = await searchParams;
  const problem = formProblem(RATING_ERRORS, first(query.error), first(query.wait));
  const unmatched = question.figures.in_filters.query === null;
  const again = commentsAddress(workspace, question.filter).replace('/comments?', '/ask?');

  return (
    <div className={`${NAME} max-w-3xl`}>
      {back}
      {heading}
      <p className="my-2 whitespace-pre-wrap text-lg"><bdi>{question.masked_question}</bdi></p>
      <p className="text-sm text-slate-700">{moment(question.created_at) ?? 'No date'} · {question.mode}</p>
      <Filters filter={question.filter} unmatched={unmatched} />
      <h2 className={HEADING}>Answer</h2>
      {question.lost_evidence ? <Alert>{question.citations.some((item) => item.note === 'comment deleted')
        ? 'All the comments quoted in this answer have been deleted.'
        : 'All the sources for this answer have been deleted.'}</Alert> : null}
      {question.outcome === 'answered' ? (
        <div className="mt-2 space-y-3">
          {question.claims.map((claim, index) => (
            <p key={index}>
              <bdi className="whitespace-pre-wrap">{claim.text}</bdi>{' '}
              {claim.citations.map((n) => (
                <a key={n} className={`${LINK} mr-1`} aria-label={`Citation ${n}`} href={`#citation-${n}`}>[{n}]</a>
              ))}
            </p>
          ))}
        </div>
      ) : (
        <>
          <p>I found no comments that answer this.</p>
          <p>{reasons[question.outcome]}</p>
        </>
      )}
      <Figures question={question} workspace={workspace} />
      {page.canEdit ? <p className="mt-3"><a className={LINK} href={again}>Ask with {unmatched ? 'the saved' : 'these'} filters</a></p> : null}
      {question.citations.length ? <Citations question={question} /> : null}
      <h2 id="rating" className={HEADING}>{page.canEdit ? 'Rate this answer' : 'Rating'}</h2>
      {problem ? <Alert>{problem}</Alert> : null}
      {page.canEdit ? (
        <>
          <p className="text-sm">Everyone shares this rating. Press the selected button again to remove it.</p>
          <form method="post" action={`/actions/ask/${id}/feedback`} className="mt-3 flex gap-3">
            {(['up', 'down'] as const).map((choice) => {
              const selected = choice === question.feedback;
              return (
                <button type="submit" key={choice} name="feedback" value={selected ? 'remove' : choice} aria-pressed={selected}
                  className={`${BUTTON} aria-pressed:ring-2 aria-pressed:ring-slate-900 aria-pressed:ring-offset-2`}>
                  {choice === 'up' ? 'Up' : 'Down'}{selected ? <span aria-hidden="true"> ✓</span> : null}
                </button>
              );
            })}
          </form>
        </>
      ) : <p>{question.feedback ? `Rated ${question.feedback}` : 'Not rated'}</p>}
    </div>
  );
}
