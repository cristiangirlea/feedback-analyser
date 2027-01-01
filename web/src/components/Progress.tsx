'use client';

import { useRouter } from 'next/navigation';
import { useEffect } from 'react';
import { LINK } from './Notice';

export function Progress({ href }: { href: string }) {
  const router = useRouter();
  useEffect(() => {
    // An investigation takes minutes, and each look costs several API calls.
    const timer = setInterval(() => {
      if (!document.hidden) router.refresh();
    }, 10_000);
    return () => clearInterval(timer);
  }, [router]);
  return <a className={LINK} href={href}>Load this page again</a>;
}
