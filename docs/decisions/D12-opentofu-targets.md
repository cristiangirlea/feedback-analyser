# D12: The OpenTofu module's targets

Status: Proposal taken as written on approval, 2026-12-05
Date: 2026-12-05

## Decision

The OpenTofu module supports `docker-host` for 1.0. It also supports `cloud-vm` for one provider that a maintainer names, checked with mocks only.

## Why

The `docker-host` target can be tested for real. Applying the `cloud-vm` target creates resources that cost money, so it is checked with mocks and applying it is the operator's step.
