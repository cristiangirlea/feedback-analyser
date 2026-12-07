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

export function rateLimitText(seconds: number): string {
  return `Too many attempts. Wait ${seconds} ${seconds === 1 ? 'second' : 'seconds'} and try again.`;
}

// A wait from a page address is a number in a sensible range or the default.
export function waitFrom(value: unknown): number {
  const wait = typeof value === 'string' && /^[0-9]{1,4}$/.test(value) ? Number(value) : 0;
  return wait > 0 ? wait : 60;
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
