import { readSession } from '@/lib/session';

export default async function HomePage() {
  const state = await readSession();
  if (state.kind !== 'signed_in') return null;

  return (
    <>
      <h1 className="text-2xl font-semibold">{state.session.workspace.name}</h1>
      <p className="mt-4">Nothing is imported yet.</p>
    </>
  );
}
