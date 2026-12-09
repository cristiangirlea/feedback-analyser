import { callApi } from './api';
import type { SignInCode } from './messages';
import { publicWorkspace, publicWorkspaces, record, type Workspace } from './shape';

export type SignInOutcome =
  | { kind: 'ok'; token: string; workspace: Workspace }
  | { kind: 'problem'; codes: SignInCode[] }
  | { kind: 'choose'; workspaces: Workspace[] }
  | { kind: 'rate'; retryAfter: number | null };

const problem = (...codes: SignInCode[]): SignInOutcome => ({ kind: 'problem', codes });
// The API's token format; anything else is not put into a cookie.
const TOKEN = /^[A-Za-z0-9_-]{1,512}$/;

// Signs in at the API and turns its answer into one of this site's own outcomes, by status and error key.
export async function signIn(
  input: { email: unknown; password: unknown; workspaceId: number | null },
  address: string | undefined,
): Promise<SignInOutcome> {
  const { email, password, workspaceId } = input;
  const missing: SignInCode[] = [];
  if (typeof email !== 'string' || email.trim() === '') missing.push('email');
  if (typeof password !== 'string' || password === '') missing.push('password');
  if (missing.length > 0) return problem(...missing);

  const body: Record<string, unknown> = { email, password };
  if (workspaceId !== null) body.workspace_id = workspaceId;
  const result = await callApi('POST', '/login', { json: body, address });

  if (result.kind === 'rate_limited') return { kind: 'rate', retryAfter: result.retryAfter };
  if (result.kind === 'ok') {
    const data = record(result.body.data);
    const workspace = publicWorkspace(data?.workspace);
    if (!data || typeof data.token !== 'string' || !TOKEN.test(data.token) || !workspace) return problem('unreachable');
    return { kind: 'ok', token: data.token, workspace };
  }
  if (result.kind !== 'rejected') return problem('unreachable');

  if (result.status === 401) return problem('credentials');
  if (result.status === 403) return problem('no-workspace');
  if (result.status === 422) {
    const workspaces = publicWorkspaces(result.body.workspaces);
    if (workspaces && workspaces.length > 0) return { kind: 'choose', workspaces };
    const errors = record(result.body.errors) ?? {};
    const codes: SignInCode[] = [];
    if ('email' in errors) codes.push('email-invalid');
    if ('password' in errors) codes.push('password-invalid');
    if ('workspace_id' in errors) codes.push('workspace');
    if (codes.length > 0) return problem(...codes);
  }
  return problem('unreachable');
}
