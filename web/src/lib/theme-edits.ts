import { createHash } from 'node:crypto';
import type { ApiResult } from './api.ts';
import { positiveInteger } from './shape.ts';
import type { Preview, Target } from './theme-shapes.ts';

export const ACTIONS = ['accept', 'archive', 'rename', 'merge', 'split', 'move'] as const;
export type Action = (typeof ACTIONS)[number];
export const PROBLEMS: Record<string, string> = {
  stale_theme: 'The theme changed since you opened this page. Nothing was changed. Check the current theme before trying again.',
  theme_closed: 'This theme is closed to edits.',
  not_proposed: 'Only a proposed theme can be accepted.',
  invalid_status: 'Choose a status from the list.',
  invalid_id: 'The theme, version or selection could not be read. Open the theme again.',
  invalid_name: 'Enter a name of 1 to 80 characters on one line, without control or invisible characters. The limit includes the labels that replace personal details.',
  masking_failed: 'The name could not be masked. Nothing was saved. Enter the name again.',
  invalid_groups: 'Choose at least one of the offered groups or select segments to move.',
  duplicate_segment: 'A segment was chosen twice. Choose it only once.',
  no_embedding_model: 'This workspace has no embedding model for changing theme membership.',
  same_theme: 'Choose a different destination theme.',
  empty_merge: 'Neither theme has any segments to merge.',
  empty_remainder: 'Leave at least one segment behind when splitting off a single group.',
  missing: 'The theme, segment or suggestion could no longer be found.',
  forbidden: 'Your role in this workspace does not allow this.',
  unreachable: 'The service could not confirm the change. Check the current theme before trying again.',
  confirm: 'Confirm the change before submitting it.',
};

export function editProblem(result: Extract<ApiResult, { kind: 'rejected' }>): string {
  if (result.status === 404 || result.body.code === 'segment_moved') return 'stale_theme';
  const code = result.body.code;
  return typeof code === 'string' && Object.hasOwn(PROBLEMS, code) ? code : 'unreachable';
}

export function formId(value: unknown): number | null {
  return typeof value === 'string' && /^[1-9][0-9]{0,17}$/.test(value) ? positiveInteger(Number(value)) : null;
}

export function groupCount(value: unknown): number | null {
  const count = formId(value);
  return count && count >= 2 && count <= 5 ? count : null;
}

export function fingerprint(ids: number[]) {
  return createHash('sha256').update([...ids].sort((a, b) => a - b).join(',')).digest('hex');
}

export function selectedGroups(preview: Preview, version: number, values: Record<string, unknown>) {
  if (preview.version !== version) return 'stale_theme';
  const ticks = Object.keys(values).filter((key) => key.startsWith('group-'));
  if (!ticks.length || ticks.some((key) => values[key] !== 'yes')) return 'invalid_groups';
  const chosen = preview.groups.filter(({ ids }) => ticks.includes('group-' + fingerprint(ids)));
  return chosen.length === ticks.length ? chosen.map(({ ids }) => ids) : 'stale_theme';
}

export function hasDestinations(choices: Target[], next: { status: string; cursor: string }[]) {
  return choices.length > 0 || next.length > 0;
}

export function destination(value: unknown) {
  if (typeof value !== 'string') return null;
  const [id, version, ...extra] = value.split(':');
  const into = formId(id);
  const into_version = formId(version);
  return into && into_version && !extra.length ? { into, into_version } : null;
}
