import { saveFirstAccount } from './support';

export default async function globalSetup(): Promise<void> {
  await saveFirstAccount();
}
