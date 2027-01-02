import Link from 'next/link';
import { LINK } from './Notice';
import { moment } from '@/lib/import-shapes';
import type { Evidence } from '@/lib/investigation-shapes';

export function Source({ item }: { item: Evidence }) {
  if (item.deleted) return <>{item.note ?? 'source deleted'}</>;
  return (
    <p className="text-sm">
      <Link href={`/comments/${item.comment_id}`} prefetch={false} className={LINK} target="_blank" rel="noopener">
        Comment {item.comment_id}<span className="sr-only"> (opens in another tab)</span>
      </Link>
      {' · '}{moment(item.date) ?? 'No date'} · {item.rating === null ? 'No rating' : `Rating ${item.rating}`}
    </p>
  );
}
