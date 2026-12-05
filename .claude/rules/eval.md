---
paths:
  - "eval/**"
---
# The experiments

- The product's own code makes the predictions. `eval/` only scores files; it never re-implements
  a stage.
- A public dataset is used only when it is pinned in `docs/data.md` with a licence that allows
  commercial use.
- How a prediction meets its label is written in the experiment's design file before the run.
- A generated item is regenerated, never edited by hand.
- Results-page wording: figures and intervals only, no adjectives and no ranking words. Where an
  interval includes zero, write "did not establish a difference", never "no difference".
- Every figure on a page exists in the published data.
- Paths are scrubbed from records and pages.
- A results page may name the open-source part it was measured against, with figures only.
