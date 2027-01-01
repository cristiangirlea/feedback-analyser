import { expect, type Page } from '@playwright/test';
import { reviewer } from './seed_investigations';
import { sessionToken, STORED_MARKER } from './support';

type Row = { id: number; masked_question: string; feedback: string | null; outcome: string };
let inviter: string;
export const mainQuestion = 'Why did the umbrellas leak?';

export async function reader(page: Page) {
  // The comment tests need almost all of the original owner's allowance for the minute.
  if (!inviter) {
    const owner = await reviewer(page, 'owner');
    inviter = await sessionToken(page);
    await owner.api.dispose();
  }
  const viewer = await reviewer(page, 'viewer', inviter);
  const history: Row[] = await viewer.read('questions?per_page=50');
  const find = (text: string) => history.find((item) => item.masked_question.startsWith(text))!;
  const main = find(mainQuestion);
  // The bridge can complete a search with no matches even without a writer.
  async function seedUnmatched() {
    const response = await viewer.api.post(`/api/v1/workspaces/${viewer.workspace}/questions`, {
      headers: { Authorization: `Bearer ${await sessionToken(page)}` },
      data: { question: `${STORED_MARKER} Where are the handles made?`, language: 'absent' },
    });
    expect(response.status()).toBe(201);
    return (await response.json()).data.id as number;
  }
  return { ...viewer, history, find, main, seedUnmatched };
}
