---
paths:
  - "web/**"
---
# The web front end (Next.js)

- Next.js and React, served on the same origin as the API. No second origin and no cross-origin
  calls to the API.
- Every number links to its rows: the filter (workspace, period, source, theme, sentiment,
  analysis run) is part of the page address, and opening the number lists the rows of that filter.
- The front end computes no counts of its own; a count and its list come from the API.
- Masked parts render as labels such as `[PERSON]` or `[EMAIL]`. Never try to show or guess the
  original text.
- An answer is shown with its citations, or as the refusal. No model-made statement without a
  source.
- End-to-end tests run against the real API, not against mocked responses.
