# T5: The generation model

Status: Open, 2026-12-05
Date: 2026-12-05

## Decision

The generation model is not chosen yet. The choice stays open between a 26B model and a 20B
model until both are measured on Ask's answer schema, before release 0.2.

## What was found

- A 26B model served by llama.cpp produced 200 output tokens in 7.0 seconds (28.5 tokens a
  second) on the reference machine, while other work was running on it.
- The first call ran at 2.3 tokens a second, most likely a cold start or other load on the
  server.

## What this changes in the build

- Nothing in the code depends on which model is loaded.
- The model server's address and the model name are configuration.

## Not tested

The 20B model, and either model on Ask's answer schema.
