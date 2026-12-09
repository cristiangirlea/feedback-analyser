import type { NextConfig } from 'next';
import { BASE_POLICY, FIXED_HEADERS } from './entry/headers.mjs';

const nextConfig: NextConfig = {
  reactStrictMode: true,
  // A self-contained server in .next/standalone for the production image.
  output: 'standalone',
  poweredByHeader: false,
  // No request or fetch lines from the server: an address can carry a search's words.
  logging: false,
  // For a server started without the production entry, which sets the same headers on every response.
  async headers() {
    return [{ source: '/:path*', headers: [{ key: 'Content-Security-Policy', value: BASE_POLICY }, ...FIXED_HEADERS] }];
  },
};

export default nextConfig;
