# D10: Where the question-set generator is built

Status: Proposal taken as written on approval, 2026-12-05
Date: 2026-12-05

## Decision

The question-set generator is built in a separate data-generation repository, kept private, as its first consumer.

## Why

The generator belongs beside the recipe and the held-out set it produces, and this project becomes its first real user.
