import { postHoldAction } from '@/lib/hold-action';

// Quarantines the row masking holds the import at, so masking goes on with the next rows.
export async function POST(request: Request, { params }: { params: Promise<{ import: string }> }) {
  return postHoldAction(request, params, 'skip');
}
