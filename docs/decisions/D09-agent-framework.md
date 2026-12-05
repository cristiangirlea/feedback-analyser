# D9: Where the agent runs

Status: Proposal taken as written on approval, 2026-12-05
Date: 2026-12-05

## Decision

The agent uses LangGraph in the analyst, in one module only, for the showcase. The Laravel AI SDK keeps carrying Ask in the app.

## Why

The Laravel AI SDK already carries Ask, so LangGraph is added only where it shows something, and confining it to one module keeps the rest simple.

## Alternative

Use the Laravel AI SDK's agents in the app instead of LangGraph in the analyst.
