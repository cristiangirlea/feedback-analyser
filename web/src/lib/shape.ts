// What the API sends is never handed on: each object is rebuilt here from the fields named below.
export type Role = 'owner' | 'editor' | 'viewer';
export type Workspace = { id: number; name: string; role: Role };
export type User = { id: number; name: string; email: string };

const ROLES: readonly string[] = ['owner', 'editor', 'viewer'];

export function record(value: unknown): Record<string, unknown> | null {
  return typeof value === 'object' && value !== null && !Array.isArray(value) ? (value as Record<string, unknown>) : null;
}

export function positiveInteger(value: unknown): number | null {
  return typeof value === 'number' && Number.isSafeInteger(value) && value > 0 ? value : null;
}

export function publicWorkspace(value: unknown): Workspace | null {
  const raw = record(value);
  const id = positiveInteger(raw?.id);
  if (!raw || id === null || typeof raw.name !== 'string' || typeof raw.role !== 'string' || !ROLES.includes(raw.role)) return null;
  return { id, name: raw.name, role: raw.role as Role };
}

// A list with one entry that cannot be read is not a list to show part of.
export function publicWorkspaces(value: unknown): Workspace[] | null {
  if (!Array.isArray(value)) return null;
  const list: Workspace[] = [];
  for (const item of value) {
    const workspace = publicWorkspace(item);
    if (!workspace) return null;
    list.push(workspace);
  }
  return list;
}

export function publicUser(value: unknown): User | null {
  const raw = record(value);
  const id = positiveInteger(raw?.id);
  if (!raw || id === null || typeof raw.name !== 'string' || typeof raw.email !== 'string') return null;
  return { id, name: raw.name, email: raw.email };
}
