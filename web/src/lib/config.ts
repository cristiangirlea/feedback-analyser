import { parseSiteOrigin } from './origin.ts';

// Server-side settings only; nothing here reaches the browser.
export const SESSION_COOKIE = 'fa_session';

const DEFAULT_API_INTERNAL_URL = 'http://localhost:8080';
// The API's default life of a sign-in token (30 days); used only when the token list does not name it.
const DEFAULT_SESSION_SECONDS = 43200 * 60;

export function apiBase(): string {
  return (process.env.API_INTERNAL_URL || DEFAULT_API_INTERNAL_URL).replace(/\/+$/, '');
}

// Required: the start fails without it, and every state-changing request is compared with it.
export function siteOrigin(): string {
  return parseSiteOrigin(process.env.SITE_ORIGIN);
}

export function fallbackSessionSeconds(): number {
  const value = Number(process.env.SESSION_FALLBACK_SECONDS);
  return Number.isInteger(value) && value > 0 ? value : DEFAULT_SESSION_SECONDS;
}

// Secure everywhere except local development, which runs over http.
export function cookieSecure(): boolean {
  return process.env.NODE_ENV !== 'development';
}
