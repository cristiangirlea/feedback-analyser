import { headers } from 'next/headers';
import { redirect } from 'next/navigation';
import { clientAddress } from './address';
import { SIGN_IN_AGAIN, failureText } from './failure';
import type { Caller, Read } from './imports';
import { FORBIDDEN_TEXT } from './messages';
import { readSession, type Session } from './session';

export type Params = Record<string, string | string[] | undefined>;

// The session of a page inside the signed-in layout, with what its calls to the API need.
export async function pageCaller(): Promise<{ session: Session; caller: Caller; canEdit: boolean; canDelete: boolean } | null> {
  const state = await readSession();
  if (state.kind !== 'signed_in') return null;
  const { session } = state;
  return {
    session,
    caller: { token: session.token, address: clientAddress(await headers()), workspaceId: session.workspace.id },
    // The API decides; this only keeps forms away from someone it would refuse.
    canEdit: session.workspace.role !== 'viewer',
    // Deleting a source takes its comments with it, which is for an owner.
    canDelete: session.workspace.role === 'owner',
  };
}

/**
 * What a page says when the API did not give it what it asked for. A refused token sends the
 * person to sign in again, where the cookie is cleared.
 */
export function unavailableText(read: Exclude<Read<unknown>, { kind: 'ok' }>, missing: string): string {
  if (read.kind === 'missing') return missing;
  if (read.kind === 'forbidden') return FORBIDDEN_TEXT;
  if (read.kind === 'gone') return 'The uploaded file is no longer kept.';
  const text = failureText(read);
  if (text === null) redirect(SIGN_IN_AGAIN);
  return text;
}

export function first(value: string | string[] | undefined): string | undefined {
  return Array.isArray(value) ? value[0] : value;
}

// An id from a page address: digits only, or nothing.
export function idOf(value: string): number | null {
  return /^[1-9][0-9]{0,17}$/.test(value) && Number.isSafeInteger(Number(value)) ? Number(value) : null;
}
