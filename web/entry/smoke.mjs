// Run by the check after a build: `npm start` must be the production entry, which shows in the
// headers of a redirect the framework answers before any of the application's own code runs.
import { spawn } from 'node:child_process';

const port = '3987';
const origin = `http://127.0.0.1:${port}`;
const server = spawn('npm', ['start'], {
  env: { ...process.env, NODE_ENV: 'production', HOSTNAME: '127.0.0.1', PORT: port, SITE_ORIGIN: origin },
  stdio: 'inherit',
});

async function redirect() {
  for (let tries = 0; tries < 60; tries += 1) {
    try {
      return await fetch(`${origin}/login/`, { redirect: 'manual' });
    } catch {
      await new Promise((resolve) => setTimeout(resolve, 500));
    }
  }
  throw new Error('npm start did not answer');
}

let failure = '';
try {
  const answer = await redirect();
  const frame = answer.headers.get('x-frame-options');
  const policy = answer.headers.get('content-security-policy') ?? '';
  if (answer.status !== 308) failure = `expected the trailing-slash redirect, got ${answer.status}`;
  else if (frame !== 'DENY' || !policy.includes("frame-ancestors 'none'")) failure = 'the redirect from npm start lacks the security headers';
  if (!failure) {
    // A page is only usable when its scripts are served too.
    const page = await (await fetch(`${origin}/login`)).text();
    const script = page.match(/\/_next\/static\/[^"']+\.js/);
    if (!script) failure = 'the sign-in page names no script';
    else if ((await fetch(origin + script[0])).status !== 200) failure = `npm start does not serve ${script[0]}`;
  }
} catch (error) {
  failure = error instanceof Error ? error.message : String(error);
}
server.kill('SIGTERM');
if (failure) {
  console.error(failure);
  process.exit(1);
}
console.log('npm start: the production entry answers, headers on its redirect, scripts served');
process.exit(0);
