import { isIP } from 'node:net';

// Written by the production entry from the connection; the names match entry/address.mjs.
const HEADER = 'x-client-address';
const KEY = 'CLIENT_ADDRESS_KEY';

// The browser's address, or nothing when the entry did not write the header (as under `next dev`).
export function clientAddress(headers: Headers): string | undefined {
  const key = process.env[KEY];
  const value = headers.get(HEADER);
  if (!key || !value || !value.startsWith(`${key} `)) return undefined;
  const address = value.slice(key.length + 1);
  return isIP(address) ? address : undefined;
}
