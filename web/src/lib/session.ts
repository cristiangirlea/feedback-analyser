import { cache } from 'react';
import { cookies, headers } from 'next/headers';
import { clientAddress } from './address';
import { callApi, type ApiResult } from './api';
import { SESSION_COOKIE } from './config';
import type { Failure } from './failure';
import { positiveInteger, publicUser, publicWorkspace, publicWorkspaces, record, type User, type Workspace } from './shape';

export type Session = { token: string; user: User; workspace: Workspace };

export type SessionState = { kind: 'signed_in'; session: Session } | { kind: 'anonymous' } | Failure;

function failure(result: ApiResult): Failure {
  if (result.kind === 'unauthorised') return { kind: 'expired' };
  if (result.kind === 'rate_limited') return result;
  return { kind: 'unreachable' };
}

// The person and the workspace the token is bound to, as the API tells them for this token.
export async function readIdentity(
  token: string,
  address: string | undefined,
): Promise<{ kind: 'ok'; user: User; workspaceId: number; workspace?: Workspace } | Failure> {
  const result = await callApi('GET', '/me', { token, address });
  if (result.kind !== 'ok') return failure(result);
  const data = record(result.body.data);
  const user = publicUser(data?.user);
  const workspaceId = positiveInteger(data?.current_workspace_id);
  if (!user || workspaceId === null) return { kind: 'unreachable' };
  const workspace = publicWorkspaces(data?.workspaces)?.find((item) => item.id === workspaceId);
  return { kind: 'ok', user, workspaceId, workspace };
}

export const readSession = cache(async (): Promise<SessionState> => {
  const token = (await cookies()).get(SESSION_COOKIE)?.value;
  if (!token) return { kind: 'anonymous' };
  const address = clientAddress(await headers());

  const identity = await readIdentity(token, address);
  if (identity.kind !== 'ok') return identity;

  // Reuse the current membership when it fits on the first page, leaving a call for the queue count.
  if (identity.workspace) return { kind: 'signed_in', session: { token, user: identity.user, workspace: identity.workspace } };
  const shown = await callApi('GET', `/workspaces/${identity.workspaceId}`, { token, address });
  if (shown.kind !== 'ok') return failure(shown);
  const workspace = publicWorkspace(shown.body.data);
  if (!workspace) return { kind: 'unreachable' };

  return { kind: 'signed_in', session: { token, user: identity.user, workspace } };
});

// The most pages of the API's workspace list one request follows; beyond it the page says there are more.
export const WORKSPACE_PAGES = 20;

export type WorkspaceList = { kind: 'ok'; workspaces: Workspace[]; more: boolean } | Failure;

// The person's workspaces through the paged list, cursor by cursor, at the API's own page size.
export async function listWorkspaces(token: string, address: string | undefined): Promise<WorkspaceList> {
  const workspaces: Workspace[] = [];
  let cursor: string | null = null;
  for (let page = 0; page < WORKSPACE_PAGES; page += 1) {
    const query: string = cursor ? `?cursor=${encodeURIComponent(cursor)}` : '';
    const result = await callApi('GET', `/workspaces${query}`, { token, address });
    if (result.kind !== 'ok') return failure(result);
    const rows = publicWorkspaces(result.body.data);
    if (!rows) return { kind: 'unreachable' };
    workspaces.push(...rows);
    const next = record(result.body.meta)?.next_cursor;
    cursor = typeof next === 'string' && next !== '' ? next : null;
    if (!cursor) return { kind: 'ok', workspaces, more: false };
  }
  return { kind: 'ok', workspaces, more: true };
}
