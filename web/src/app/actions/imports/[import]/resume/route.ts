import { postHoldAction } from '@/lib/hold-action';

// Lets masking try the row it holds the import at again, with a fresh count of retries.
export async function POST(request: Request, { params }: { params: Promise<{ import: string }> }) {
  return postHoldAction(request, params, 'resume');
}
