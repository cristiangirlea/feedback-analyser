# T3: The standard grouping engine on our own vectors

Status: Decided by measurement, 2026-12-05
Date: 2026-12-05

## Decision

The standard engine of the themes package (BERTopic, an optional extra) runs on vectors computed
elsewhere, and later data is added by merging models. This records how to drive that dependency.

## What was found

- Tested with bertopic 0.17.4, umap-learn 0.6.0, hdbscan 0.8.44, scikit-learn 1.9.1, numpy 2.5.5
  and Python 3.13, on synthetic feedback about 10 themes, with no embedding model loaded.
- 2,000 texts gave 26 topics in 16.8 seconds with a peak of 698 MiB.
- `transform` called without `embeddings=` fails. The online path needs float64 vectors and fails on float32.
- Three ways were tried to add 500 later texts that bring 2 new themes:

| Way | Effect on existing topics and assignments | New themes |
| --- | --- | --- |
| Transform only | 2,000 of 2,000 kept | Spread over old topics or left unassigned |
| `partial_fit` (online) | 1,750 of 2,000 kept; every label renamed | Absorbed; a fixed number of groups adds none |
| `merge_models` | All 26 ids and labels kept, 4 topics added; assigning the old documents again moved 192 of 2,000 | Get new ids |

## What this changes in the build

- The adapter always passes `embeddings=`.
- Later data is added by fitting a second model on the new items and merging it into the first
  with `merge_models`: the only way found that keeps existing topic ids and labels and also
  finds new themes.
- The caller stores the topic id of each document. Documents already assigned are never
  transformed again with a merged model: doing so moved 192 of 2,000.
- The online path (`partial_fit`) is not used.
