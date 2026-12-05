# T2: Structured output through the Laravel AI SDK

Status: Decided by measurement, 2026-12-05
Date: 2026-12-05

## Decision

Ask gets structured output through the Laravel AI SDK's `openai-compatible` driver, with the
model's thinking turned off for every call.

## What was found

- Tested with laravel/ai 1.5.0 on Laravel 13 (laravel/framework 13.45.0, PHP 8.4), against a
  llama.cpp server (build b11321).
- With thinking turned off, 10 of 10 calls returned output that parsed and matched the schema,
  with every quote taken verbatim from a cited comment. Calls took 7 to 50 seconds.
- With the default setup, 1 of 3 calls was valid; the other two came back as an empty structured
  result with no exception. The reasoning has no length limit and the JSON only starts after it.
  A reasoning-budget field set to zero did not turn thinking off.
- The driver throws when `models.text.default` is not set. The SDK's default timeout is 60 seconds.
- Composer timed out after 20 minutes on a Windows bind mount; in a named volume it took 30 seconds.

## What this changes in the build

- Ask uses an agent class that implements `HasProviderOptions` and returns
  `['chat_template_kwargs' => ['enable_thinking' => false]]`. The `agent()` helper cannot carry
  this option, so it is not used for Ask.
- The agent class sets a token cap with `#[MaxTokens]` and passes an explicit timeout above the
  longest call seen.
- `models.text.default` is always set in the configuration.
- An empty structured result is a failure and never an answer.
- PHP dependencies are installed into a named volume, not a Windows bind mount.

## Not tested

The plain-HTTP fallback that bypasses the SDK was not run, because the SDK path works.
