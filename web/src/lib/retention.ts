import { createHmac, timingSafeEqual } from 'node:crypto';
import type { Caller } from './imports.ts';
import { day } from './investigation-shapes.ts';
import { record } from './shape.ts';
import { count } from './theme-shapes.ts';

export const RETENTION = '/workspaces/retention';

export function months(value: unknown): number | null {
  return typeof value === 'string' && /^[1-9][0-9]{0,2}$/.test(value) && Number(value) <= 120 ? Number(value) : null;
}

export function setting(value: unknown) {
  const number = record(value)?.retention_months;
  if (number === null) return { months: null };
  return typeof number === 'number' && months(String(number)) ? { months: number } : null;
}

export function preview(value: unknown, requested: number) {
  const data = record(value);
  const total = count(data?.count);
  if (!data || total === null || !day(data.before) || data.months !== requested) return null;
  return { before: data.before, count: total, months: requested };
}

type Preview = NonNullable<ReturnType<typeof preview>>;
export function confirmation(caller: Caller, shown: Preview) {
  return createHmac('sha256', caller.token).update(['retention', caller.workspaceId, shown.months, shown.count, shown.before].join('/')).digest('hex');
}

export function confirmed(caller: Caller, shown: Preview, proof: unknown) {
  return typeof proof === 'string' && /^[0-9a-f]{64}$/.test(proof) &&
    timingSafeEqual(Buffer.from(proof), Buffer.from(confirmation(caller, shown)));
}
