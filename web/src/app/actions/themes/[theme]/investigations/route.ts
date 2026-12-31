import { NextResponse } from 'next/server';
import { callerOf, refusal, signedOut, withCode } from '@/lib/action';
import { callApi } from '@/lib/api';
import { idFrom, isSameOrigin, readInput, refuseForeignOrigin, see } from '@/lib/http';
import { readAlerts } from '@/lib/investigations';
import { publicInvestigation } from '@/lib/investigation-shapes';

export async function POST(request: Request, { params }: { params: Promise<{ theme: string }> }) {
  if (!isSameOrigin(request)) return refuseForeignOrigin();
  const input = await readInput(request, ['form']);
  if (input instanceof NextResponse) return input;
  const id = idFrom((await params).theme);
  if (!id) return see(withCode('/themes', 'missing'));
  const back = `/themes/${id}`;
  const caller = await callerOf(request, back);
  if (caller instanceof NextResponse) return caller;
  let alert = idFrom(input.values.alert_id);
  const week = input.values.alert_week;
  if (week !== undefined) {
    if (input.values.alert_id !== undefined || typeof week !== 'string') return see(withCode(back, 'invalid_alert'));
    // The board gives a week only, so resolve its id on submission.
    const alerts = await readAlerts(caller, id);
    if (alerts.kind === 'expired') return signedOut();
    if (alerts.kind === 'rate_limited') return see(withCode(back, 'rate', alerts.retryAfter));
    if (alerts.kind !== 'ok') return see(withCode(back, alerts.kind === 'missing' ? 'missing' : 'unreachable'));
    alert = alerts.value.find((item) => item.week === week)?.id ?? null;
    if (!alert) return see(withCode(back, 'invalid_alert'));
  }
  if (!alert && input.values.alert_id !== undefined) return see(withCode(back, 'invalid_alert'));
  const result = await callApi('POST', `/workspaces/${caller.workspaceId}${back}/investigations`, {
    ...caller, json: { alert_id: alert },
  });
  if (result.kind === 'ok') {
    const run = publicInvestigation(result.body.data);
    if (result.status === 201 && run?.status === 'queued' && run.theme.id === id && run.alert_id === alert) {
      return see(`/investigations/${run.id}`);
    }
  } else {
    const refused = refusal(result, back);
    if (refused) return refused;
    if (result.kind === 'rejected') {
      const code = result.body.code;
      if (result.status === 404 || (result.status === 422 && code === 'invalid_alert')) return see(withCode(back, 'invalid_alert'));
      if (result.status === 409 && (code === 'theme_closed' || code === 'investigation_in_progress')) return see(withCode(back, code));
    }
  }
  return see(withCode(back, 'unreachable'));
}
