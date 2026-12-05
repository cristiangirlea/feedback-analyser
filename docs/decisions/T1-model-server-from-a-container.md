# T1: Reaching the model server from a container

Status: Decided by measurement, 2026-12-05
Date: 2026-12-05

## Decision

A container reaches a model server on the host as `host.docker.internal`. The address is
configuration (`LLM_BASE_URL`), and the Compose file maps the name on every service that calls
the model server, so the same file works on a Linux host.

## What was found

- Tested with Docker Desktop 29.8.2 on Windows and curlimages/curl 8.11.1 inside a container,
  against a model server bound to the loopback address only.
- `host.docker.internal` reached the server's health endpoint, and so did a name mapped to
  `host-gateway`. The server's loopback-only bind was left as it was.
- The loopback address, the default bridge address (`172.17.0.1`), `gateway.docker.internal` and
  host networking all failed.
- Docker Desktop forwards `host.docker.internal` to the host's loopback address. This behaviour
  is specific to Docker Desktop.

## What this changes in the build

- Every Compose service that calls the model server sets
  `extra_hosts: ["host.docker.internal:host-gateway"]`.
- The model server's address is read from `LLM_BASE_URL`; no code holds a host or port of its own.
- No service uses the bridge address or host networking to reach the model server.

## Not tested

A Linux host. There a server bound to the loopback address only is not reachable from a
container, and the model server has to bind the Docker bridge address instead.
