import type { CommentFilter } from './comment-shapes.ts';

// The values of the comment list's form. Written from the query the API applied, or, after a
// refusal only, from the query that was sent, so a person can correct the refused field.
export type FilterForm = {
  q: string;
  question?: string;
  part?: string;
  theme?: string;
  themeSentiment?: string;
  source: string;
  import: string;
  from: string;
  to: string;
  rating: string;
  language: string;
  labels: [string, string][];
};

export function formOf(filter: CommentFilter): FilterForm {
  const text = (value: string | number | null) => (value === null ? '' : String(value));
  return {
    q: text(filter.q),
    ...(filter.question ? { question: String(filter.question), part: filter.part } : {}),
    ...(filter.theme ? { theme: String(filter.theme), themeSentiment: filter.themeSentiment ?? '' } : {}),
    source: text(filter.source),
    import: text(filter.import),
    from: text(filter.from),
    to: text(filter.to),
    rating: text(filter.rating),
    language: text(filter.language),
    labels: filter.labels,
  };
}

// The longest label list the API takes, so the longest one the page's form can hold.
const MAX_LABELS = 5;
const DATE = /^(|[0-9]{4}-[0-9]{2}-[0-9]{2})$/;
const CONTROL = /[\u0000-\u001f\u007f]/;

// What each field of the form can send: an empty field is sent as empty, and import only from its hidden field.
const SENT: Record<Exclude<keyof FilterForm, 'labels' | 'themeSentiment'> | 'theme_sentiment', (value: string) => boolean> = {
  question: (value) => /^[1-9][0-9]{0,17}$/.test(value) && Number.isSafeInteger(Number(value)),
  part: (value) => value === 'cited' || value === 'read',
  theme: (value) => /^(none|[1-9][0-9]{0,17})$/.test(value),
  theme_sentiment: (value) => value === 'negative' || value === 'mixed',
  q: (value) => value.length <= 1000 && !CONTROL.test(value),
  source: (value) => /^(|[1-9][0-9]{0,17})$/.test(value),
  import: (value) => /^[1-9][0-9]{0,17}$/.test(value),
  from: (value) => DATE.test(value),
  to: (value) => DATE.test(value),
  // Any number the browser's number control submits, of any size, so a refused one can be corrected.
  rating: (value) => /^(|-?[0-9]+(\.[0-9]+)?([eE][-+]?[0-9]+)?)$/.test(value),
  language: (value) => value.length <= 35 && !CONTROL.test(value),
};

const LABEL_KEY = /^label\[(0|[1-9][0-9]?)\]\[(name|value)\]$/;

// A form decodes a plus as a space; null for a part that is not valid percent-encoded UTF-8.
function decoded(text: string): string | null {
  try {
    return decodeURIComponent(text.replace(/\+/g, ' '));
  } catch {
    return null;
  }
}

/*
 * The form's values as they were sent in a refused query, for refilling the form.
 * The board also shows the retained fields and keeps them when paging through sources. A
 * field sent another way (twice, without a value, not as text, out of its shape) is left out, and
 * so are all the labels when any label part is.
 */
export function sentForm(query: string): FilterForm {
  const scalars = new Map<string, string | null>();
  const pairs = new Map<number, { name?: string; value?: string }>();
  let labelsRead = true;
  for (const part of query.split('&')) {
    if (part === '') continue;
    const at = part.indexOf('=');
    const key = decoded(at < 0 ? part : part.slice(0, at));
    if (key === null) continue;
    const value = at < 0 ? null : decoded(part.slice(at + 1));
    if (Object.hasOwn(SENT, key)) {
      const field = key as keyof typeof SENT;
      scalars.set(field, scalars.has(field) || value === null || !SENT[field](value) ? null : value);
      continue;
    }
    if (!key.startsWith('label')) continue;
    const match = LABEL_KEY.exec(key);
    const pair = match ? (pairs.get(Number(match[1])) ?? {}) : null;
    if (!match || !pair || value === null || value === '' || pair[match[2] as 'name' | 'value'] !== undefined) {
      labelsRead = false;
      continue;
    }
    pair[match[2] as 'name' | 'value'] = value;
    pairs.set(Number(match[1]), pair);
  }

  const labels: [string, string][] = [];
  for (let n = 0; n < pairs.size; n += 1) {
    const pair = pairs.get(n);
    if (pair?.name === undefined || pair.value === undefined || labels.some(([name]) => name === pair.name)) labelsRead = false;
    else labels.push([pair.name, pair.value]);
  }
  const scalar = (field: keyof typeof SENT) => scalars.get(field) ?? '';
  const theme = scalar('theme');
  const sentiment = scalar('theme_sentiment');
  const keepTheme = theme && !scalar('q').trim();
  return {
    ...(scalar('question') && scalar('part') ? { question: scalar('question'), part: scalar('part') } : {}),
    ...(keepTheme ? { theme, themeSentiment: sentiment } : {}),
    q: scalar('q'),
    source: scalar('source'),
    import: scalar('import'),
    from: scalar('from'),
    to: scalar('to'),
    rating: scalar('rating'),
    language: scalar('language'),
    labels: labelsRead && labels.length <= MAX_LABELS ? labels : [],
  };
}
