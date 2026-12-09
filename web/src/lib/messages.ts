// Every message a person reads is written here; nothing is copied from the API's answers.
export type Field = 'email' | 'password' | 'workspace';
export type Problem = { field?: Field; text: string };

export const UNREACHABLE_TEXT = 'The service cannot be reached just now. Try again in a moment.';
export const CREDENTIALS_TEXT = 'The email or password is wrong.';
export const CHOOSE_WORKSPACE_TEXT = 'Choose a workspace to sign in to.';
export const EXPIRED_TEXT = 'Your session has ended. Sign in again.';
export const UNREVOKED_TEXT =
  'You are signed out in this browser, but the service could not be told. The old session stays valid there until it expires or is revoked.';

// Shown wherever the switch page's address carries the code, also when the page itself cannot be shown.
export const SWITCH_FAILURES: Record<string, string> = {
  switch: 'The workspace was not switched, because your current session could not be ended. You are still in the same workspace. Try again in a moment.',
  'switch-live':
    'The workspace was not switched, because your current session could not be ended. You are still in the same workspace. A sign-in for the other workspace was made and could not be withdrawn, so it may still be active. You, or an owner of that workspace, can revoke it in the token list of that workspace through the API; otherwise it ends when it expires.',
};

export function switchFailure(code: unknown): string | null {
  return typeof code === 'string' && Object.hasOwn(SWITCH_FAILURES, code) ? SWITCH_FAILURES[code] : null;
}

export const RATE_LIMIT_LATER_TEXT = 'Too many attempts. Try again later.';

// A time is named only when the API gave one.
export function rateLimitText(seconds: number | null): string {
  if (seconds === null) return RATE_LIMIT_LATER_TEXT;
  return `Too many attempts. Wait ${seconds} ${seconds === 1 ? 'second' : 'seconds'} and try again.`;
}

// A wait from a page address is a number in a sensible range, or none.
export function waitFrom(value: unknown): number | null {
  const wait = typeof value === 'string' && /^[0-9]{1,4}$/.test(value) ? Number(value) : 0;
  return wait > 0 ? wait : null;
}

// Sign-in problems by code: the code travels in the handler's answer or the page address, the text stays here.
export const SIGN_IN_PROBLEMS = {
  email: { field: 'email', text: 'Enter your email address.' },
  'email-invalid': { field: 'email', text: 'Enter a valid email address.' },
  password: { field: 'password', text: 'Enter your password.' },
  'password-invalid': { field: 'password', text: 'This password cannot be used. Check it and try again.' },
  workspace: { field: 'workspace', text: 'This account has more than one workspace. Choose one to sign in to.' },
  credentials: { text: CREDENTIALS_TEXT },
  'no-workspace': { text: 'This account belongs to no workspace, so it cannot sign in yet.' },
  unreachable: { text: UNREACHABLE_TEXT },
} as const satisfies Record<string, Problem>;

export type SignInCode = keyof typeof SIGN_IN_PROBLEMS;

export function signInProblem(code: unknown, wait: unknown): Problem | null {
  if (code === 'rate') return { text: rateLimitText(waitFrom(wait)) };
  return typeof code === 'string' && Object.hasOwn(SIGN_IN_PROBLEMS, code) ? SIGN_IN_PROBLEMS[code as SignInCode] : null;
}

// Sources and imports. A code travels in a page address or comes from the API; the words stay here.
export const OTHER_WORKSPACE_TEXT =
  'This address is of a list in another workspace than the one you are signed in to. Switch to that workspace to see it.';
export const FORBIDDEN_TEXT = 'Your role in this workspace does not allow this.';

export const IMPORT_STATUS: Record<string, string> = {
  uploaded: 'Uploaded; waiting for its columns to be chosen',
  queued: 'Waiting to be read',
  running: 'Being read',
  parsed: 'Read; its new rows wait for masking',
  finished: 'Finished',
  failed: 'Failed',
};

export function importStatusText(status: string): string {
  return Object.hasOwn(IMPORT_STATUS, status) ? IMPORT_STATUS[status] : 'In an unknown state';
}

export const IMPORT_FAILURES: Record<string, string> = {
  too_many_bad_rows: 'Too large a share of its rows were bad, so the import was stopped. Correct the file and upload it again.',
  too_many_rows: 'The file has more rows than one import may have. Split it and upload the parts.',
  job_failed: 'The import stopped because of a fault in the service. Upload the file again.',
  upload_missing: 'The uploaded file could no longer be read. Upload it again.',
  no_columns: 'The first row of the file does not name its columns.',
  too_many_columns: 'The file has more columns than a file may have.',
  column_name_invalid: 'A column name in the file is too long to be a name, or holds a control character. Correct the file and upload it again.',
  invalid_json: 'The file is not one JSON array of objects from start to end. Correct the file and upload it again.',
  stalled: 'The import made no progress for a day, so it was stopped and its upload deleted. Upload the file again.',
  no_mapping: 'No columns were chosen for this file.',
  not_started: 'No columns were chosen within a day, so the upload was deleted. Upload the file again.',
  held_unresolved: 'Masking was held at one row, and nobody skipped the row or tried it again before the hold ran out, so the import was stopped and its upload deleted. Upload the file again.',
};

export function importFailureText(failure: string | null): string {
  return failure !== null && Object.hasOwn(IMPORT_FAILURES, failure) ? IMPORT_FAILURES[failure] : 'The import failed.';
}

export const ROW_STATUS: Record<string, string> = {
  pending: 'New; waits for masking',
  stored: 'New; stored',
  duplicate: 'Seen before',
  quarantined: 'Bad row',
};

export const ROW_REASONS: Record<string, string> = {
  malformed_row: 'The row could not be read as a row of this file',
  invalid_encoding: 'The row is not valid UTF-8 text',
  missing_text: 'The comment text is empty',
  text_too_long: 'The comment text is too long',
  invalid_date: 'The date is not written as an ISO date, such as 2026-03-01',
  invalid_rating: 'The rating is not a whole number from 0 to 100',
  line_too_long: 'The line is too long',
  duplicate_column: 'Two properties of the object come to the same column name',
  mask_failed: 'Masking the text failed',
  mask_timed_out: 'Masking the text kept running out of time',
  mask_refused: 'The masking service refused the text',
  mask_invalid_answer: 'The masking service answered with something that does not fit the text',
  mask_grapheme_too_long: 'One character of the text is longer than masking takes',
};

// Why masking holds an import at a row: its jobs kept ending without an answer.
export const HELD_REASONS: Record<string, string> = {
  mask_timed_out: 'masking it kept running out of time',
  mask_failed: 'masking it kept failing',
};

export function heldReasonText(reason: string): string {
  return Object.hasOwn(HELD_REASONS, reason) ? HELD_REASONS[reason] : 'masking it kept ending without an answer';
}

export const SKIPPED_TEXT = 'Bad row; skipped by a maintainer';

export function rowReasonText(reason: string | null): string {
  if (reason === null) return '';
  return Object.hasOwn(ROW_REASONS, reason) ? ROW_REASONS[reason] : 'The row was refused';
}

export const SHOWN_TEXT: Record<string, string> = {
  read: 'Rows read',
  new: 'New rows',
  duplicate: 'Rows seen before',
  rejected: 'Bad rows',
};

// Problems of the source, upload and mapping forms, by the code in the page address.
export const SOURCE_PROBLEMS: Record<string, string> = {
  name: 'Enter a name of at most 120 characters.',
  confirm: 'Tick the box to confirm the deletion.',
  forbidden: FORBIDDEN_TEXT,
  missing: 'This source no longer exists.',
  unreachable: UNREACHABLE_TEXT,
};

export const UPLOAD_PROBLEMS: Record<string, string> = {
  file: 'Choose a CSV or JSON text file.',
  columns: 'The first row of the file does not name its columns: a name is missing, is there twice, or there are too many. If the first row is not column names, untick the box and upload again.',
  names: 'A column name in the file is longer than 64 characters or holds a control character, so it may be text and not a name. If the first row is not column names, untick the box and upload again.',
  json: 'The file is not one JSON array of objects from start to end.',
  delimiter: 'The file can be split into columns in more than one way. Use one delimiter throughout, and put cells that hold it in quotes.',
  'too-large': 'The file is larger than an upload may be.',
  forbidden: FORBIDDEN_TEXT,
  missing: 'This source no longer exists.',
  unreachable: UNREACHABLE_TEXT,
};

export const MAPPING_PROBLEMS: Record<string, string> = {
  text: 'Choose the column that holds the comment text.',
  twice: 'A column can have one role only.',
  column: 'Choose columns from the lists.',
  personal: 'A column chosen as the external id or as a label looks like personal data or free text. Those columns are stored unmasked, so choose another or none.',
  mapping: 'These columns cannot be used for this file. Choose again.',
  started: 'This import was started before.',
  gone: 'The uploaded file is no longer kept. Upload it again.',
  forbidden: FORBIDDEN_TEXT,
  unreachable: UNREACHABLE_TEXT,
};

// Problems of the skip and resume buttons of a held import, by the code in the page address.
export const HOLD_PROBLEMS: Record<string, string> = {
  'not-held': 'Masking no longer waits on this row: someone acted on it already, or the import has ended.',
  changed: 'Masking is held at another row now, or the hold began again since this page was loaded. Look at the hold below before you act.',
  expired: 'The hold ran out before this reached the service, so the import was stopped and its upload deleted.',
  forbidden: FORBIDDEN_TEXT,
  unreachable: UNREACHABLE_TEXT,
};

// A file without a single row has no columns to choose from.
export const NO_ROWS_SAVED_TEXT = 'This file has no rows, so there are no columns to choose. It can be started with the columns saved for this source, and will finish with nothing imported.';
export const NO_ROWS_TEXT = 'This file has no rows, so there is nothing to map and nothing to import. Upload a file that has rows.';

export function formProblem(problems: Record<string, string>, code: unknown, wait: unknown): string | null {
  if (code === 'rate') return rateLimitText(waitFrom(wait));
  return typeof code === 'string' && Object.hasOwn(problems, code) ? problems[code] : null;
}
