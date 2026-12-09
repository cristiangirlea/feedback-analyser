import type { ApiResult } from './api.ts';
import type { Held } from './import-shapes.ts';

// What a person may do about an import that masking holds at one row.
export const HOLD_ACTIONS = ['skip', 'resume'] as const;
export type HoldAction = (typeof HOLD_ACTIONS)[number];

// The notice the import's page shows after each, by the code in its address.
export const HOLD_NOTICES: Record<HoldAction, string> = {
  skip: 'The row was skipped: it is listed as a bad row, and masking goes on with the next rows.',
  resume: 'Masking tries the row again.',
};

// A refusal of the API by its code: the hold changed since the page was loaded, or ran out and failed the import.
const CONFLICTS: Record<string, string> = { hold_changed: 'changed', held_unresolved: 'expired' };

/**
 * Where the answer of the API sends the person, once a refused token or a limit has been dealt
 * with: the import's page with a notice, the page with a problem code, or the sources when the
 * import is gone. Nothing the API wrote is handed on.
 */
export function afterHold(result: ApiResult, importId: number, action: HoldAction): string {
  const page = `/imports/${importId}`;
  if (result.kind === 'ok') return `${page}?notice=${action}`;
  if (result.kind !== 'rejected') return `${page}?error=unreachable`;
  if (result.status === 404) return '/sources?error=missing';
  if (result.status === 403) return `${page}?error=forbidden`;
  if (result.status === 409) {
    const reason = String(result.body.reason);
    return `${page}?error=${Object.hasOwn(CONFLICTS, reason) ? CONFLICTS[reason] : 'not-held'}`;
  }
  return `${page}?error=unreachable`;
}

/**
 * What the report shows of a hold: nothing unless masking holds a parsed import; the hold alone
 * for someone who may not manage sources; and the buttons with it for someone who may.
 */
export function holdView(status: string, held: Held | null, canEdit: boolean): 'none' | 'hold' | 'hold-and-actions' {
  if (status !== 'parsed' || held === null) return 'none';
  return canEdit ? 'hold-and-actions' : 'hold';
}
