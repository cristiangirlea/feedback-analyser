# syntax=docker/dockerfile:1@sha256:572cebbc2b15e6f84c077742952674889cb63cd5e9b80abdffcbe587b6f19183
#
# Targets: `check` (lint, type check, unit tests and the production build run in it with no
# network), `e2e` (the Playwright runner) and the default, the production image: the Next.js
# standalone server on port 3000, as a non-root user, able to run with a read-only
# root file system and a tmpfs on /app/.next/cache.

FROM node:22-alpine@sha256:4e5e4d771c83a7427bf92fa7706b43a3bb0e0374ff2583319a4af2e46e05e694 AS base
ENV NEXT_TELEMETRY_DISABLED=1
WORKDIR /app

FROM base AS deps
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund

FROM deps AS check
COPY . .

# The framework copies environment files into the standalone output; none may reach the image,
# from there or from the other folders the runtime stage copies.
FROM check AS build
RUN npm run build \
    && found="$(find .next/standalone .next/static public entry -name '.env*')" \
    && if [ -n "$found" ]; then echo "environment files in what the image is built from: $found" >&2; exit 1; fi

# The Playwright version here and in package.json must match.
FROM mcr.microsoft.com/playwright:v1.63.0-noble@sha256:eff16c30e6f3f4af0a03fa4b706120d5e9b0891c344a27d64559aff5900a4a27 AS e2e
ENV NEXT_TELEMETRY_DISABLED=1
WORKDIR /e2e
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund --ignore-scripts
COPY playwright.config.ts tsconfig.json ./
COPY e2e ./e2e
CMD ["npx", "playwright", "test"]

FROM base AS runtime
ENV NODE_ENV=production \
    HOSTNAME=0.0.0.0 \
    PORT=3000
RUN addgroup -g 10001 -S web && adduser -u 10001 -S -G web -H -s /sbin/nologin web \
    && mkdir -p /app/.next/cache && chown 10001:10001 /app/.next/cache
COPY --from=build /app/.next/standalone ./
COPY --from=build /app/.next/static ./.next/static
COPY --from=build /app/public ./public
COPY entry/start.mjs entry/address.mjs entry/headers.mjs entry/query.mjs ./entry/
USER 10001:10001
EXPOSE 3000

HEALTHCHECK --interval=30s --timeout=5s --start-period=20s --retries=3 \
    CMD wget -qO /dev/null http://127.0.0.1:3000/login || exit 1

# The entry reads each connection's address, sets the fixed headers, then starts the standalone server.
CMD ["node", "entry/start.mjs"]
