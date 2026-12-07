import { siteOrigin } from '@/lib/config';

// A missing or malformed required setting stops the start, with the reason on the last line of the log.
export function requireSettings(): void {
  try {
    siteOrigin();
  } catch (error) {
    console.error(error instanceof Error ? error.message : 'SITE_ORIGIN could not be read');
    process.exit(1);
  }
}
