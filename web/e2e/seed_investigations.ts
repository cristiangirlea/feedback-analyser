import { readFileSync } from 'node:fs';
import { expect, type Page } from '@playwright/test';
import { apiContext, COMMENTS_FILE, PASSWORD, SESSION_COOKIE, unique, WEB_ORIGIN, type Person } from './support';

const { person, owner, bulk } = JSON.parse(readFileSync(COMMENTS_FILE, 'utf8')) as {
  person: Person; owner: string; bulk: { workspace: number; owner: string };
};

type Row = { id: number; status: string; theme: { id: number; name: string }; alert_week: string | null; decision: string | null };

export async function reviewer(page: Page, role = 'editor', invitedBy = bulk.owner) {
  const api = await apiContext();
  const path = `/api/v1/workspaces/${bulk.workspace}`;
  const invited = await api.post(`${path}/members`, {
    headers: { Authorization: `Bearer ${invitedBy}` }, data: { email: `${unique(role)}@example.test`, role },
  });
  expect(invited.status()).toBe(201);
  const registered = await api.post('/api/v1/register', {
    data: { name: role, password: PASSWORD, invitation: (await invited.json()).data.secret },
  });
  expect(registered.status()).toBe(201);
  const token = (await registered.json()).data.token as string;
  await page.context().addCookies([{ name: SESSION_COOKIE, value: token, url: WEB_ORIGIN, httpOnly: true, secure: true, sameSite: 'Strict' }]);

  async function read(address: string, other = false) {
    const prefix = other ? `/api/v1/workspaces/${person.own.id}` : path;
    const answer = await api.get(`${prefix}/${address}`, { headers: { Authorization: `Bearer ${other ? owner : token}` } });
    expect(answer.status(), address).toBe(200);
    return (await answer.json()).data;
  }

  async function limitRequests() {
    const identity = () => api.get('/api/v1/me', { headers: { Authorization: `Bearer ${token}` } });
    const left = Number((await identity()).headers()['x-ratelimit-remaining']);
    for (let i = 0; i < left; i += 10) {
      await Promise.all(Array.from({ length: Math.min(10, left - i) }, identity));
    }
    expect((await identity()).status()).toBe(429);
  }

  const rows: Row[] = await read('investigations?per_page=50');
  const pending = (theme: number) => rows.find((row) => row.theme.name === `Umbrellas ${theme}` && row.status === 'awaiting_approval')!;
  const show = async (row: Row, target = page) => {
    await target.goto(`/investigations/${row.id}`);
    await expect(target.getByRole('heading', { level: 1 })).toHaveText(`Investigation ${row.id}`);
  };
  return { api, rows, read, pending, show, limitRequests, starter: person.name, workspace: bulk.workspace };
}
