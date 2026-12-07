// Which address a request came from, read from the connection and never taken from the client on faith.
import { isIP } from 'node:net';

export const CLIENT_ADDRESS_HEADER = 'x-client-address';
export const CLIENT_ADDRESS_KEY = 'CLIENT_ADDRESS_KEY';

// TRUSTED_PROXY_HOPS: how many proxies of the stack stand between the browser and this server.
// Above 0 it is right only when this listener can be reached through exactly that many proxies
// and no other way, and each of them appends the address it saw; otherwise it stays 0, since a
// client that reaches the listener directly, or a count too high, lets the client choose the address.
export function readHops(value) {
  if (value === undefined || value === '') return 0;
  if (!/^(0|[1-9][0-9]?)$/.test(value)) {
    throw new Error('TRUSTED_PROXY_HOPS must be a whole number from 0 to 99: the proxies of this stack in front of this server');
  }
  return Number(value);
}

// An IPv4 address on a dual-stack socket arrives as ::ffff:a.b.c.d.
function plain(address) {
  const text = String(address ?? '').trim();
  return text.toLowerCase().startsWith('::ffff:') && isIP(text.slice(7)) === 4 ? text.slice(7) : text;
}

// Each trusted proxy appended the address it saw, so the browser's is `hops` places from the end;
// anything further left was written by the client.
export function clientAddress(remoteAddress, forwardedFor, hops) {
  const socket = plain(remoteAddress);
  const fallback = isIP(socket) ? socket : '';
  if (hops === 0) return fallback;
  const chain = [...String(forwardedFor ?? '').split(','), socket].map(plain);
  const candidate = chain[chain.length - 1 - hops];
  return candidate !== undefined && isIP(candidate) ? candidate : fallback;
}
