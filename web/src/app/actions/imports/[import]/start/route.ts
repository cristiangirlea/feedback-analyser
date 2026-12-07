import { NextResponse } from 'next/server';
import { callerOf, refusal, signedOut, withCode } from '@/lib/action';
import { callApi } from '@/lib/api';
import { idFrom, isSameOrigin, readInput, refuseForeignOrigin, see } from '@/lib/http';
import { mappingFromForm } from '@/lib/import-shapes';
import { readPreview } from '@/lib/imports';
import { record } from '@/lib/shape';

// Starts an import with the columns the form chose, named by their place in the API's own preview.
export async function POST(request: Request, { params }: { params: Promise<{ import: string }> }) {
  if (!isSameOrigin(request)) return refuseForeignOrigin();
  const input = await readInput(request, ['form']);
  if (input instanceof NextResponse) return input;

  const importId = idFrom((await params).import);
  if (importId === null) return see(withCode('/sources', 'missing'));
  const back = `/imports/${importId}/mapping`;

  const caller = await callerOf(request, back);
  if (caller instanceof NextResponse) return caller;

  // A file without rows has no columns to choose: the form then asks for the columns saved on the source, which the API holds.
  let body: Record<string, unknown> = {};

  if (input.values.saved !== '1') {
    const preview = await readPreview(caller, importId);
    if (preview.kind === 'expired') return signedOut();
    if (preview.kind === 'rate_limited') return see(withCode(back, 'rate', preview.retryAfter));
    if (preview.kind === 'missing') return see(withCode('/sources', 'missing'));
    if (preview.kind !== 'ok') return see(withCode(back, preview.kind === 'unreachable' ? 'unreachable' : preview.kind));

    const choice = mappingFromForm(input.values, preview.value.columns);
    if (!choice.ok) return see(withCode(back, choice.problem));
    body = { column_mapping: choice.mapping };
  }

  const result = await callApi('POST', `/workspaces/${caller.workspaceId}/imports/${importId}/start`, {
    token: caller.token,
    address: caller.address,
    json: body,
  });
  if (result.kind === 'ok') return see(`/imports/${importId}`);

  const refused = refusal(result, back);
  if (refused) return refused;
  if (result.kind !== 'rejected') return see(withCode(back, 'unreachable'));

  if (result.status === 404) return see(withCode('/sources', 'missing'));
  if (result.status === 409) return see(`/imports/${importId}?notice=started`);
  if (result.status === 422) {
    // Which field the API refused decides the message; its words are not handed on.
    const fields = Object.keys(record(result.body.errors) ?? {});
    const unmasked = fields.some((field) => field === 'column_mapping.external_id' || field === 'column_mapping.labels');
    return see(withCode(back, unmasked ? 'personal' : 'mapping'));
  }
  return see(withCode(back, 'unreachable'));
}
