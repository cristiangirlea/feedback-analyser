import Link from 'next/link';
import { Alert, BUTTON, Info, LINK } from '@/components/Notice';
import { HOLD_NOTICES, holdView } from '@/lib/hold';
import { SHOWN, code, sizeText, type Shown } from '@/lib/import-shapes';
import { NO_SUCH, readImport, readRows } from '@/lib/imports';
import {
  HOLD_PROBLEMS,
  ROW_REASONS,
  ROW_STATUS,
  SHOWN_TEXT,
  SKIPPED_TEXT,
  formProblem,
  heldReasonText,
  importFailureText,
  importStatusText,
  rowReasonText,
} from '@/lib/messages';
import { first, idOf, pageCaller, unavailableText, type Params } from '@/lib/page';

const MISSING = 'This import does not exist.';
const NOTICES: Record<string, string> = {
  'same-file': 'This file was uploaded to this source before. This is the import it made then; nothing was added.',
  started: 'This import was started before.',
  ...HOLD_NOTICES,
};
// Statuses in which the job is still at work, so the figures can still change.
const UNFINISHED = ['queued', 'running'];

// The filter of the list is the page address: which count, which reason, and where the page starts.
function address(id: number, show: Shown, reason: string | null, cursor: string | null = null): string {
  const query = new URLSearchParams({ show });
  if (reason) query.set('reason', reason);
  if (cursor) query.set('cursor', cursor);
  return `/imports/${id}?${query.toString()}`;
}

export default async function ImportReportPage({ params, searchParams }: { params: Promise<{ import: string }>; searchParams: Promise<Params> }) {
  const page = await pageCaller();
  if (!page) return null;
  const importId = idOf((await params).import);
  const query = await searchParams;

  const found = importId === null ? NO_SUCH : await readImport(page.caller, importId);
  if (found.kind !== 'ok') {
    return (
      <>
        <h1 className="text-2xl font-semibold">Import</h1>
        <Alert testId="service-problem">{unavailableText(found, MISSING)}</Alert>
      </>
    );
  }

  const report = found.value;
  const asked = first(query.show);
  const show: Shown = SHOWN.find((name) => name === asked) ?? 'rejected';
  const askedReason = code(first(query.reason));
  const reason = show === 'rejected' && askedReason !== null && Object.hasOwn(ROW_REASONS, askedReason) ? askedReason : null;
  const cursor = first(query.cursor) ?? null;
  const notice = NOTICES[first(query.notice) ?? ''];
  const problem = formProblem(HOLD_PROBLEMS, first(query.error), first(query.wait));
  const held = report.held;
  const holdShown = holdView(report.status, held, page.canEdit);

  const list = await readRows(page.caller, report.id, { show, reason, cursor });

  return (
    <>
      <p className="text-sm">
        <Link href={`/sources/${report.sourceId}`} prefetch={false} className={LINK}>
          The source of this import
        </Link>
      </p>
      <h1 className="mt-2 text-2xl font-semibold">Import</h1>
      <p data-testid="import-file" className="mt-2 text-sm text-slate-700">
        {[report.uploadedAt ? `Uploaded ${report.uploadedAt}` : null, report.format ? `${report.format.toUpperCase()} file` : null, sizeText(report.sizeBytes)]
          .filter(Boolean)
          .join(', ')}
      </p>
      {notice ? <Info>{notice}</Info> : null}
      {problem ? <Alert testId="hold-problem">{problem}</Alert> : null}
      <p className="mt-4">
        Status: <span data-testid="import-status" data-status={report.status} className="font-medium">{importStatusText(report.status)}</span>
      </p>
      {report.status === 'failed' ? (
        <Alert testId="import-failure">
          {importFailureText(report.failure)}
          {held ? ` The row it was held at is line ${held.line}: ${heldReasonText(held.reason)}.` : null}
          {held?.until ? (
            <>
              {' '}
              The hold ran out at <span data-testid="held-until">{held.until}</span>.
            </>
          ) : null}
        </Alert>
      ) : null}
      {holdShown !== 'none' && held ? (
        <section aria-label="Masking is held" className="mt-4 max-w-xl">
          <Alert testId="import-held">
            Masking is held at line <span data-testid="held-line">{held.line}</span>: {heldReasonText(held.reason)}. No more rows are masked until
            someone who may manage sources skips this row or tries it again.{' '}
            {held.until ? (
              <>
                If nobody does by <span data-testid="held-until">{held.until}</span>, the import fails and its upload is deleted.
              </>
            ) : (
              'If nobody does in time, the import fails and its upload is deleted.'
            )}
          </Alert>
          {holdShown === 'hold-and-actions' ? (
            <div className="mt-3 flex flex-wrap gap-3">
              <form method="post" action={`/actions/imports/${report.id}/skip`}>
                <input type="hidden" name="confirm" value="1" />
                <input type="hidden" name="hold" value={held.id ?? ''} />
                <button type="submit" data-testid="hold-skip" className={BUTTON}>
                  Skip this row
                </button>
              </form>
              <form method="post" action={`/actions/imports/${report.id}/resume`}>
                <input type="hidden" name="confirm" value="1" />
                <input type="hidden" name="hold" value={held.id ?? ''} />
                <button type="submit" data-testid="hold-resume" className={BUTTON}>
                  Try this row again
                </button>
              </form>
            </div>
          ) : null}
        </section>
      ) : null}
      {report.status === 'uploaded' && page.canEdit ? (
        <p className="mt-2">
          <Link href={`/imports/${report.id}/mapping`} prefetch={false} className={LINK}>
            Choose its columns
          </Link>
        </p>
      ) : null}
      {UNFINISHED.includes(report.status) ? (
        <p className="mt-2 text-sm text-slate-700">
          The file is still being read.{' '}
          <Link href={address(report.id, show, reason)} prefetch={false} className={LINK}>
            Load this page again
          </Link>{' '}
          to see how far it is.
        </p>
      ) : null}

      <h2 className="mt-8 text-lg font-semibold">Rows</h2>
      <p className="mt-1 max-w-xl text-sm text-slate-700">Each number opens the rows it counts. A row is shown as its line in the file, never as its content.</p>
      <dl data-testid="counts" className="mt-2 grid max-w-xl grid-cols-2 gap-x-6 gap-y-2 sm:grid-cols-4">
        {SHOWN.map((name) => (
          <div key={name}>
            <dt className="text-sm text-slate-700">{SHOWN_TEXT[name]}</dt>
            <dd className="text-xl font-semibold">
              <Link
                href={address(report.id, name, null)}
                prefetch={false}
                data-testid={`count-${name}`}
                aria-current={name === show ? 'true' : undefined}
                className={LINK}
              >
                {report.rows[name]}
              </Link>
            </dd>
          </div>
        ))}
      </dl>

      <h2 className="mt-8 text-lg font-semibold">{SHOWN_TEXT[show]}</h2>
      {show === 'rejected' ? (
        <p className="mt-1 max-w-xl text-sm text-slate-700">
          A bad row is listed with its line in the file and the reason. Its content is not kept: correct the file and upload it again.
        </p>
      ) : null}
      {list.kind !== 'ok' ? (
        <Alert testId="service-problem">{unavailableText(list, MISSING)}</Alert>
      ) : (
        <>
          <p className="mt-2 text-sm">
            <span data-testid="rows-total">{list.value.total}</span> {list.value.total === 1 ? 'row' : 'rows'}
            {reason ? (
              <>
                {' '}
                with the reason &ldquo;{rowReasonText(reason)}&rdquo;.{' '}
                <Link href={address(report.id, show, null)} prefetch={false} className={LINK}>
                  Show every reason
                </Link>
              </>
            ) : null}
          </p>
          {list.value.rows.length === 0 ? null : (
            <table data-testid="rows" className="mt-2 w-full max-w-3xl border-collapse text-left text-sm">
              <thead>
                <tr className="border-b border-slate-400">
                  <th scope="col" className="py-2 pr-4 font-medium">
                    Line
                  </th>
                  <th scope="col" className="py-2 pr-4 font-medium">
                    Outcome
                  </th>
                  <th scope="col" className="py-2 font-medium">
                    Reason
                  </th>
                </tr>
              </thead>
              <tbody>
                {list.value.rows.map((row) => (
                  <tr key={row.line} data-line={row.line} className="border-b border-slate-300">
                    <td className="py-2 pr-4">{row.line}</td>
                    <td className="py-2 pr-4">{row.skipped ? SKIPPED_TEXT : (ROW_STATUS[row.status] ?? 'Unknown')}</td>
                    <td className="py-2">
                      {row.reason ? (
                        <Link href={address(report.id, 'rejected', row.reason)} prefetch={false} data-reason={row.reason} className={LINK}>
                          {rowReasonText(row.reason)}
                        </Link>
                      ) : null}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          )}
          {list.value.next ? (
            <p className="mt-4">
              <Link href={address(report.id, show, reason, list.value.next)} prefetch={false} rel="next" className={LINK}>
                Next rows
              </Link>
            </p>
          ) : null}
        </>
      )}
    </>
  );
}
