# D5: Where the held-out question set lives

Status: Proposal taken as written on approval, 2026-12-05
Date: 2026-12-05

## Decision

The held-out question set is kept outside this repository, in a separate data-generation repository that is private, beside the recipe that made it. When a new set replaces it, the old set is published in full.

## Why

Keeping the set beside its recipe lets it be regenerated, and keeping it out of the public repository stops it leaking into tuning. Publishing it in full once it is replaced lets anyone check the figures.
