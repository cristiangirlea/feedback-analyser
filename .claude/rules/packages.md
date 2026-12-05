---
paths:
  - "packages/**"
---
# The packages (retrieval, themes, evaluation)

- Each package knows nothing about feedback, the app or the other packages. It imports nothing
  from `app/`, `analyst/` or `eval/`.
- Each has its own manifest, README, tests and version. Its tests run with no product code
  present.
- The standard implementation is a second implementation behind the same interface, installed as
  an optional extra. The package works without the extra.
- Retrieval (`packages/retrieval`, PHP): a search without a scope is refused. The bridge and the
  Laravel AI SDK plug in through interfaces; the package depends on neither.
- Themes (`packages/themes`, Python): the same input gives the same output, so no sampling and no
  random projection. A person's edits are rules that every later run obeys; a run that cannot
  fails and names the rule. It reads no database and calls no model.
- Evaluation (`packages/evaluation`, Python): it scores prediction files and never runs a stage
  of a product.
