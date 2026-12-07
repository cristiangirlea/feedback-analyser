// A failure of the service or a refusal belongs to the page; a problem with a field is shown on the field.
export function Alert({ children, testId = 'page-problem' }: { children: React.ReactNode; testId?: string }) {
  return (
    <p data-testid={testId} role="alert" className="mt-4 max-w-xl rounded border border-red-300 bg-red-50 p-3 text-red-900">
      {children}
    </p>
  );
}

export function Info({ children, testId = 'page-notice' }: { children: React.ReactNode; testId?: string }) {
  return (
    <p data-testid={testId} role="status" className="mt-4 max-w-xl rounded border border-slate-300 bg-white p-3">
      {children}
    </p>
  );
}

export const LINK = 'underline focus-visible:outline focus-visible:outline-2';
export const BUTTON = 'rounded bg-slate-900 px-4 py-2 font-medium text-white focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2';
export const FIELD = 'mt-1 w-full rounded border border-slate-400 px-3 py-2';
