import { positiveInteger, record } from './shape.ts';

// Sources, imports and their rows as this site shows them: each rebuilt from named fields of the API's answer.
export type Mapping = {
  text: string;
  externalId: string | null;
  date: string | null;
  rating: string | null;
  language: string | null;
  labels: string[];
};
export type Source = { id: number; name: string; mapping: Mapping | null };
export type Counts = { read: number; new: number; duplicate: number; rejected: number };
// A file is told by when it was uploaded, its format and its size: the name it had is not kept.
export type Import = {
  id: number;
  sourceId: number;
  uploadedAt: string | null;
  format: string | null;
  sizeBytes: number | null;
  status: string;
  failure: string | null;
  // The row masking waits on a person for, or waited on when the import failed: its line, a reason code, the hold's id and its deadline.
  held: Held | null;
  rows: Counts;
};
// The id names the hold a skip or a resume is meant for; `until` is when the import fails if nobody acts.
export type Held = { id: string | null; line: number; reason: string; until: string | null };
export type Column = { name: string; personal: boolean; freeText: boolean };
export type Preview = { columns: Column[]; hasHeader: boolean; recordsRead: number };
export type Row = { line: number; status: string; reason: string | null; skipped: boolean };

export const MAX_LABELS = 5;
// The counts of a report, which are also the lists a person can open.
export const SHOWN = ['read', 'new', 'duplicate', 'rejected'] as const;
export type Shown = (typeof SHOWN)[number];

const CODE = /^[a-z][a-z0-9_]{0,31}$/;
const HOLD_ID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;

// The id of a hold as the API writes it; anything else is not sent back.
export function holdId(value: unknown): string | null {
  return typeof value === 'string' && HOLD_ID.test(value) ? value : null;
}

function text(value: unknown): string | null {
  return typeof value === 'string' && value !== '' ? value : null;
}

function count(value: unknown): number | null {
  return typeof value === 'number' && Number.isSafeInteger(value) && value >= 0 ? value : null;
}

// A moment as the API writes it, shown as a date and a time in UTC; anything else is not shown.
// A deadline keeps its seconds: the API acts until the last of them.
export function moment(value: unknown, seconds = false): string | null {
  const match = typeof value === 'string' ? /^([0-9]{4}-[0-9]{2}-[0-9]{2})T([0-9]{2}:[0-9]{2})(:[0-9]{2})(?:\.[0-9]+)?Z$/.exec(value) : null;
  return match ? `${match[1]} ${match[2]}${seconds ? match[3] : ''} UTC` : null;
}

// A size in the unit that reads best.
export function sizeText(bytes: number | null): string | null {
  if (bytes === null) return null;
  if (bytes < 1024) return `${bytes} bytes`;
  return bytes < 1024 * 1024 ? `${Math.ceil(bytes / 1024)} KB` : `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

// A status or a reason is a code; anything else is not shown.
export function code(value: unknown): string | null {
  return typeof value === 'string' && CODE.test(value) ? value : null;
}

export function publicMapping(value: unknown): Mapping | null {
  const raw = record(value);
  const column = text(raw?.text);
  if (!raw || column === null) return null;
  const labels = Array.isArray(raw.labels) ? raw.labels.filter((label): label is string => text(label) !== null).slice(0, MAX_LABELS) : [];
  return {
    text: column,
    externalId: text(raw.external_id),
    date: text(raw.date),
    rating: text(raw.rating),
    language: text(raw.language),
    labels,
  };
}

export function publicSource(value: unknown): Source | null {
  const raw = record(value);
  const id = positiveInteger(raw?.id);
  if (!raw || id === null || typeof raw.name !== 'string') return null;
  return { id, name: raw.name, mapping: publicMapping(raw.column_mapping) };
}

export function publicImport(value: unknown): Import | null {
  const raw = record(value);
  const id = positiveInteger(raw?.id);
  const sourceId = positiveInteger(raw?.source_id);
  const status = code(raw?.status);
  const rows = record(raw?.rows);
  const counts = { read: count(rows?.read), new: count(rows?.new), duplicate: count(rows?.duplicate), rejected: count(rows?.rejected) };
  if (!raw || id === null || sourceId === null || status === null) return null;
  if (counts.read === null || counts.new === null || counts.duplicate === null || counts.rejected === null) return null;
  return {
    id,
    sourceId,
    uploadedAt: moment(raw.created_at),
    format: code(raw.format),
    sizeBytes: count(raw.size_bytes),
    status,
    failure: code(raw.failure),
    held: publicHeld(raw.held),
    rows: counts as Counts,
  };
}

export function publicHeld(value: unknown): Held | null {
  const raw = record(value);
  const line = positiveInteger(raw?.line);
  const reason = code(raw?.reason);
  return line === null || reason === null ? null : { id: holdId(raw?.id), line, reason, until: moment(raw?.until, true) };
}

// Only the columns: the kinds and lengths of the first rows are not shown, and no value was ever sent.
export function publicPreview(value: unknown): Preview | null {
  const raw = record(value);
  if (!raw || !Array.isArray(raw.columns)) return null;
  const columns: Column[] = [];
  for (const item of raw.columns) {
    const column = record(item);
    const name = text(column?.name);
    if (!column || name === null) return null;
    columns.push({ name, personal: column.personal === true, freeText: column.free_text === true });
  }
  return { columns, hasHeader: raw.has_header !== false, recordsRead: count(raw.records_read) ?? 0 };
}

export function publicRow(value: unknown): Row | null {
  const raw = record(value);
  const line = positiveInteger(raw?.line);
  const status = code(raw?.status);
  if (!raw || line === null || status === null) return null;
  return { line, status, reason: code(raw.reason), skipped: raw.skipped === true };
}

// A list with one entry that cannot be read is not a list to show part of.
export function listOf<T>(value: unknown, rebuild: (item: unknown) => T | null): T[] | null {
  if (!Array.isArray(value)) return null;
  const list: T[] = [];
  for (const item of value) {
    const rebuilt = rebuild(item);
    if (rebuilt === null) return null;
    list.push(rebuilt);
  }
  return list;
}

export type MappingChoice = { ok: true; mapping: Record<string, unknown> } | { ok: false; problem: 'text' | 'twice' | 'column' };

/**
 * The mapping a form chose, as the API takes it. The form sends the place of a column in the
 * preview, never a name, so only names the API itself listed are sent back to it.
 */
export function mappingFromForm(values: Record<string, unknown>, columns: Column[]): MappingChoice {
  const invalid = Symbol('invalid');
  const pick = (field: string): string | null | typeof invalid => {
    const value = values[field];
    if (value === undefined || value === '') return null;
    if (typeof value !== 'string' || !/^(0|[1-9][0-9]{0,3})$/.test(value)) return invalid;
    return columns[Number(value)]?.name ?? invalid;
  };

  const single = { text: pick('text'), external_id: pick('external_id'), date: pick('date'), rating: pick('rating'), language: pick('language') };
  const labels = Array.from({ length: MAX_LABELS }, (_, index) => pick(`label_${index + 1}`));
  const all = [...Object.values(single), ...labels];

  if (all.includes(invalid)) return { ok: false, problem: 'column' };
  if (single.text === null) return { ok: false, problem: 'text' };
  const chosen = all.filter((name): name is string => typeof name === 'string');
  if (new Set(chosen).size !== chosen.length) return { ok: false, problem: 'twice' };

  return { ok: true, mapping: { ...single, labels: labels.filter((name): name is string => typeof name === 'string') } };
}

// The place of a saved column in a preview, for the option a form shows as chosen.
export function placeOf(columns: Column[], name: string | null | undefined): string {
  const at = name ? columns.findIndex((column) => column.name === name) : -1;
  return at === -1 ? '' : String(at);
}
