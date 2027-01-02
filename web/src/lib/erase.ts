import { callApi, type ApiResult } from './api.ts';
import { withCode } from './codes.ts';
import type { Caller } from './imports.ts';
import { FORBIDDEN_TEXT } from './messages.ts';
import { record } from './shape.ts';

export const ERASE_PAGE = '/workspaces/erase';

export const ERASE_PROBLEMS: Record<string, string> = {
  name: 'Enter the workspace name exactly as shown.',
  password: 'The password was not accepted. Enter your current password, up to 72 bytes.',
  changed: 'The current workspace has changed. Check its name before continuing.',
  forbidden: FORBIDDEN_TEXT,
  missing: 'This workspace is no longer available.',
  exporting: 'An export of this workspace is in progress. Erase the workspace when the export has ended.',
  busy: 'Another change is in progress. Try again in a moment.',
  unreachable: 'The service could not confirm the erase. Check whether the workspace still exists before trying again.',
};

export async function eraseWorkspace(caller: Caller, fields: Record<string, unknown>, send = callApi): Promise<ApiResult> {
  // A tab can outlive a switch to another workspace with the same name.
  if (fields.workspace_id !== String(caller.workspaceId)) return { kind: 'rejected', status: 409, body: {} };
  const { name, password } = fields;
  return send('DELETE', `/workspaces/${caller.workspaceId}`, {
    token: caller.token, address: caller.address, json: { name, password },
  });
}

export function afterErase(result: ApiResult): { location: string; clear: boolean } {
  if (result.kind === 'ok' && result.status === 204) return { location: '/login?notice=erased', clear: true };
  if (result.kind === 'unauthorised') return { location: '/login?expired=1', clear: true };

  const back = (code: string, wait?: number | null) => ({ location: withCode(ERASE_PAGE, code, wait), clear: false });
  if (result.kind === 'rate_limited') return back('rate', result.retryAfter);
  if (result.kind === 'rejected') {
    if (result.status === 403) return back('forbidden');
    if (result.status === 404) return back('missing');
    if (result.status === 409) return back('changed');
    if (result.status === 423) return back('exporting');
    if (result.status === 503) return back('busy');
    if (result.status === 422) {
      const errors = record(result.body.errors);
      if (errors?.name && errors?.password) return back('both');
      if (errors?.name) return back('name');
      if (errors?.password) return back('password');
    }
  }
  return back('unreachable');
}
