import Link from 'next/link';
import { BUTTON, LINK } from './Notice';
import { moment } from '@/lib/import-shapes';
import { stateText } from '@/lib/investigations';
import type { Run } from '@/lib/investigation-shapes';

export function Summary({ run }: { run: Run }) {
  return (
    <div className="space-y-1 [overflow-wrap:anywhere]">
      <Link href={`/themes/${run.theme.id}`} prefetch={false} className={LINK}><bdi>{run.theme.name}</bdi></Link>
      {run.alert_week ? <p>Alert for the week of {run.alert_week}</p> : null}
      <p role="status">{stateText(run)}</p>
      <p className="text-sm text-slate-700">
        Started by <bdi>{run.started_by.name}</bdi> on {moment(run.started_at)}.
        {run.decided_by ? <> {run.decision === 'approved' ? 'Approved' : 'Rejected'} by <bdi>{run.decided_by.name}</bdi>.</> : null}
      </p>
    </div>
  );
}

export function Start({ theme, alert }: { theme: number; alert?: { id?: number; week: string } }) {
  return (
    <form method="post" action={`/actions/themes/${theme}/investigations`}>
      {alert ? <input type="hidden" name={alert.id ? 'alert_id' : 'alert_week'} value={alert.id ?? alert.week} /> : null}
      <button type="submit" className={BUTTON}>{alert ? `Investigate the week of ${alert.week}` : 'Start investigation'}</button>
    </form>
  );
}
