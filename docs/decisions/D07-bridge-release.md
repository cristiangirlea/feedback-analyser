# D7: Bridge additions as one release

Status: Proposal taken as written on approval, 2026-12-05
Date: 2026-12-05

## Decision

The bridge (php-python-ai-bridge) gains a `classify` task and a `redact` task that takes up to 32 texts. Both go out in one bridge release, 0.7.0, once both are merged and a maintainer asks for it. The sentiment stage and batched masking wait for that release.

## Why

One release for both additions avoids a release per change and gives the two dependent stages a single version to require.
