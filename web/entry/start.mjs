// The production entry: starts the Next.js standalone server after hooking the three things it does
// not offer: the address of the connection each request arrived on, its query string as it arrived,
// and headers on every response, its own redirects included.
import { randomUUID } from 'node:crypto';
import { cpSync, existsSync } from 'node:fs';
import http from 'node:http';
import { CLIENT_ADDRESS_HEADER, CLIENT_ADDRESS_KEY, clientAddress, readHops } from './address.mjs';
import { BASE_POLICY, FIXED_HEADERS } from './headers.mjs';
import { REQUEST_QUERY_HEADER, rawQuery } from './query.mjs';

let hops;
try {
  hops = readHops(process.env.TRUSTED_PROXY_HOPS);
} catch (error) {
  console.error(error.message);
  process.exit(1);
}

// The key shows the application that the headers were written here, in this process, not by a client.
const key = randomUUID();
process.env[CLIENT_ADDRESS_KEY] = key;

const createServer = http.createServer;
http.createServer = function (...options) {
  const server = createServer.apply(this, options);
  // First in line, so all are in place before the framework reads the request or writes an answer.
  server.prependListener('request', (request, response) => {
    const address = clientAddress(request.socket.remoteAddress, request.headers['x-forwarded-for'], hops);
    request.headers[CLIENT_ADDRESS_HEADER] = `${key} ${address}`;
    request.headers[REQUEST_QUERY_HEADER] = `${key} ${rawQuery(request.url)}`;
    response.setHeader('Content-Security-Policy', BASE_POLICY);
    for (const { key: name, value } of FIXED_HEADERS) response.setHeader(name, value);
  });
  return server;
};

// In the image the standalone server lies beside this folder; in a checkout it is where the build left it.
const beside = new URL('../server.js', import.meta.url);
let server = beside;
if (!existsSync(beside)) {
  // The build leaves static files outside the standalone folder; a checkout copies them in, as the image does.
  const root = new URL('../', import.meta.url);
  cpSync(new URL('.next/static', root), new URL('.next/standalone/.next/static', root), { recursive: true });
  if (existsSync(new URL('public', root))) {
    cpSync(new URL('public', root), new URL('.next/standalone/public', root), { recursive: true });
  }
  server = new URL('.next/standalone/server.js', root);
}
await import(server.href);
