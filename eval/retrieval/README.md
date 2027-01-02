# Ask retrieval

Does Ask find a comment that answers the question? How often does it return
anything when the corpus has no answer?

## Data

Rebuild the 2,000 reviews with the [question set](../questions/README.md)
selector and check the corpus hash against the public manifest. Use development
questions for tuning. For release, check the held-out split, counts and keyed
digests and use each published digest as the question id. Keep the key and
held-out file outside every checkout. Only the offline preparation step reads
them. The run volume holds the questions, relevance labels and raw predictions.

Read the pinned SciFact archive in memory. Join each title and abstract with
a line feed and join sentences with spaces. Use training claims for development
and development claims for release. Keep claims with evidence. The keys of
`evidence` give the relevant abstracts. Citations alone do not count.
See [data](../../docs/data.md) for credit and licences.

## Search and scoring

Order each corpus by SHA-256 of the UTF-8 bytes of `feedback-retrieval-408:`
followed by the id. The app masks comments and questions, stores the comments
as an import does and embeds them under one model. Ask searches the workspace
with a limit of ten. Keyword uses the product's floor. Vector uses the closest
window. Fused combines their ranks. Fused-rerank scores the candidates again
through the bridge. Vector-first and fused-first repeat the search after the
app deletes every window after the first.

Keyword reports its first score. Fused-rerank uses its first reranker score.
Vector and fused both use the first vector similarity and refuse the same
questions. The same applies to the two first-window runs. An empty list has
no score. A score equal to the threshold answers.

For each system except keyword, try the observed development scores in order,
then the next binary64 number above the maximum. Take the first threshold that
returns something for at most a third of questions without answers. Write the
shortest decimal that reads back to the same binary64 value in `tuning.json`.
Keep the counts, hit rate, returned share and input hashes with it. Held-out
scoring checks the published file against its record and never tunes.

[The design](questions.json) scores lists after refusals. Score the same lists
again as ranking alone and use ranking alone for claims. Hit rate, reciprocal
rank and NDCG at ten cover questions with answers. Returned share covers only
questions without answers, so claims omit it. Subtract vector from keyword,
fused and fused-rerank. Subtract each first-window result from its counterpart.
Use 1,000 paired bootstrap resamples with seed 402 and 95% intervals.

The first bar requires hit rate at least 0.72 and returned share at most a third.
On held-out data, a fused mode qualifies as the default with a hit-rate difference
interval above zero against vector on both groups and a returned share on
questions no larger than vector's. If both qualify, the higher hit rate on
questions wins, and a tie goes to fused without the rerank step. If neither
does, vector is the default. Use questions after refusals for the bar and the rule.

The rule first asked for a smaller returned share. Fused refuses exactly the
questions vector refuses, so it could never have qualified. A maintainer changed it
to "no larger" after the development results were seen and before any held-out
run. The choice between two modes that qualify was added at the same time.

The [held-out results](../results/retrieval/held-out/comparison/page.md) come from one run with
the published thresholds. Neither fused mode qualified, so vector is Ask's default. No system met
both parts of the bar: vector reached the hit rate and returned something for 11 of the 31
questions without answers, one more than the bar allows.

The [development results](../results/retrieval/comparison/page.md) also give the bands of
retrieval confidence, by the rule in `docs/design.md`. With vector search a returned comment was
a relevant one for 15 of 24 questions in the low band, 20 of 24 in medium and 20 of 23 in high.
Medium and high differ by little, and the bands were not measured on the held-out questions.

## Running

```sh
bash scripts/run_experiments.sh retrieval
bash scripts/run_experiments.sh retrieval --held-out --private "$PRIVATE"
```

The first command fetches both sets, searches the development questions, tunes and
writes `eval/results/retrieval/comparison/`. The second needs that folder's
`tuning.json` and `record.json`, and the private folder with the held-out questions
and their key. It refuses a folder inside a checkout, or inside the folders
named by `FEEDBACK_DATA_DIR` and `CHECK_BRIDGE_MODELS`, mounts it read-only for the
preparation alone and writes `eval/results/retrieval/held-out/comparison/`.

Each run starts a scratch PostgreSQL without a published port and removes it on exit.
The app command `evaluation:search` refuses a database whose name does not end in
`_test`, one that holds a workspace, and a role that can pass the row security. It
rolls its work back, and the tables are emptied before each of the three repeats, so that
all of them start from the same statistics. The app deletes the
stored segments before embedding, since Ask reads only comments.

The product gives the rerank step five seconds. The run allows it 120, so that a busy
machine does not end an experiment. The page gives the slowest search of each system.

`--fixture` uses invented comments, claims and the demo worker. Its scores have no
meaning.

## Limits

Language models wrote and checked the synthetic questions. A relevant review
can be missing from the labels. SciFact measures retrieval on scientific text.
The run uses one embedding model and the product's masking, which can remove
words that would otherwise match. These figures do not measure written answers.
