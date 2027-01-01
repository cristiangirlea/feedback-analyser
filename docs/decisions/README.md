# Decisions

This folder holds short notes recording the product decisions made for the feedback analyser, one file per decision. Each note states the decision, the reason for it and, where one exists, the alternative that was not taken.

| Id | Decision | Status |
| --- | --- | --- |
| D1 | [Product and repository name](D01-product-name.md) | Proposal taken as written on approval, 2026-12-05 |
| D2 | [Public repository](D02-public-repository.md) | Proposal taken as written on approval, 2026-12-05 |
| D3 | [Licence](D03-licence.md) | Proposal taken as written on approval, 2026-12-05 |
| D4 | [Which model family writes and which reviews](D04-writer-and-reviewer.md) | Proposal taken as written on approval, 2026-12-05 |
| D5 | [Where the held-out question set lives](D05-held-out-question-set.md) | Proposal taken as written on approval, 2026-12-05; where the set is kept decided 2027-01-01 |
| D6 | [Encrypted copy of original text](D06-encrypted-original-text.md) | Proposal taken as written on approval, 2026-12-05 |
| D7 | [Bridge additions as one release](D07-bridge-release.md) | Proposal taken as written on approval, 2026-12-05 |
| D8 | [Publishing the question set or results outside the repository](D08-publishing-outside-repository.md) | Proposal taken as written on approval, 2026-12-05 |
| D9 | [Where the agent runs](D09-agent-framework.md) | Proposal taken as written on approval, 2026-12-05 |
| D10 | [Where the question-set generator is built](D10-question-set-generator.md) | Proposal taken as written on approval, 2026-12-05 |
| D11 | [How the screens are built](D11-front-end.md) | Proposal taken as written on approval, 2026-12-05 |
| D12 | [The OpenTofu module's targets](D12-opentofu-targets.md) | Proposal taken as written on approval, 2026-12-05 |
| D13 | [Which parts become packages of our own](D13-packages-of-our-own.md) | Decided, 2026-12-05 |
| D14 | [Who does the hand work](D14-hand-work.md) | Proposal taken as written on approval, 2026-12-05; amended 2026-12-31 |
| D15 | [When no public set fits an experiment](D15-no-public-set.md) | Proposal taken as written on approval, 2026-12-05 |
| D16 | [When the packages become repositories of their own](D16-publishing-the-packages.md) | Proposal taken as written on approval, 2026-12-05 |
| D17 | [Naming the standard part on a results page](D17-naming-in-results.md) | Decided, 2026-12-05 |

## Technical decisions

T1 to T5 record the findings of a spike that checked four joins the design depends on, on
2026-12-05. T6 records a measurement of its own.

| Id | Decision | Status |
| --- | --- | --- |
| T1 | [Reaching the model server from a container](T1-model-server-from-a-container.md) | Decided by measurement, 2026-12-05 |
| T2 | [Structured output through the Laravel AI SDK](T2-structured-output-through-the-ai-sdk.md) | Decided by measurement, 2026-12-05 |
| T3 | [The standard grouping engine on our own vectors](T3-standard-grouping-engine-on-our-vectors.md) | Decided by measurement, 2026-12-05 |
| T4 | [Agent checkpoints in PostgreSQL](T4-agent-checkpoints-in-postgresql.md) | Decided by measurement, 2026-12-05 |
| T5 | [The generation model](T5-generation-model.md) | Open, 2026-12-05 |
| T6 | [The sentiment model](T6-sentiment-model.md) | Decided by measurement, 2026-12-05 |
