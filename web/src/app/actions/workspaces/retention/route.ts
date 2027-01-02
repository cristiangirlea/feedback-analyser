import { NextResponse } from 'next/server';
import { callerOf, refusal, withCode } from '@/lib/action';
import { callApi } from '@/lib/api';
import { isSameOrigin, readInput, refuseForeignOrigin, see } from '@/lib/http';
import { confirmed, months, preview, RETENTION, setting } from '@/lib/retention';

export async function POST(request: Request) {
  if (!isSameOrigin(request)) return refuseForeignOrigin();
  const input = await readInput(request, ['form']);
  if (input instanceof NextResponse) return input;
  const caller = await callerOf(request, RETENTION);
  if (caller instanceof NextResponse) return caller;

  const fields = input.values;
  const problem = (code: string) => see(withCode(RETENTION, code));
  if (fields.workspace_id !== String(caller.workspaceId)) return problem('changed');
  const period = fields.action === 'off' ? null : months(fields.months);
  let shown;
  if (fields.action !== 'off') {
    if (!period) return problem('months');
    if (fields.action === 'preview') return see(RETENTION + '?months=' + period);
    if (fields.action !== 'confirm' || typeof fields.count !== 'string' || !/^(0|[1-9][0-9]*)$/.test(fields.count)) return problem('changed');
    shown = preview({ months: period, before: fields.before, count: Number(fields.count) }, period);
    if (!shown || !confirmed(caller, shown, fields.proof)) return problem('changed');
  }

  const result = await callApi('PATCH', '/workspaces/' + caller.workspaceId, {
    token: caller.token, address: caller.address, json: { retention_months: period, retention_preview: shown },
  });
  if (result.kind !== 'ok') {
    if (shown && result.kind === 'rejected' && result.status === 409) {
      return see(withCode(RETENTION + '?months=' + period, 'stale'));
    }
    return refusal(result, RETENTION) ?? problem(result.kind === 'rejected' && result.status === 422 ? 'months' : 'unreachable');
  }
  return setting(result.body.data)?.months === period ? see(RETENTION + '?saved=1') : problem('unreachable');
}
