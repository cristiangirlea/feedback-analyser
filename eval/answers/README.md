# Ask answers

Ask answers the verified [development questions](../questions/README.md) on the same
2,000 product reviews as [retrieval](../retrieval/README.md). The app masks and embeds
the corpus once and asks every question in each of three rounds. Each question goes
through Ask with its usual settings. No model judges the answers.

## Reading the page

- **Shown** covers the claims a reader sees. **Written** covers the same calls before
  Ask checks the claims. Both count a refusal when search stops or the writer declines
  to answer. Only shown counts a refusal when Ask drops every claim.
- **Citation validity** divides claims with valid citations by all claims. Each claim
  needs a citation. Every quote must occur exactly in a cited review the model read.
  Ask and the scorer both check quotes, so the shown figure tests their agreement.
  It cannot establish that the quotes support the claim. If Ask trims a blank claim
  to an empty string, the scorer file uses one space because it requires non-empty
  text. The original remains in `rounds/answers.jsonl`.
- **Refusal precision** gives the share of refusals on questions without answers.
  **Refusal recall** gives the share of questions without answers that were refused.
  A slow, refused or invalid model response is an error with no claims. It counts
  against recall on a question without an answer. Citing an id the model never saw
  already makes the response invalid in Ask, so it counts as a failure rather than
  an invented citation.
- **Dropped claims** gives Ask's reasons. The number of affected answers counts each
  answer once, even when the checks spared the reader several claims.
- The first round gives 95% intervals from 1,000 bootstrap resamples with seed 402.
  The other rounds give point estimates. Changes count questions whose outcome or
  shown claim text changed between two rounds. Times include masking and search.

## Results

The [published results](../results/answers/page.md) are for prompt `ask-v1` and the
bundled model. Each round answered 34 of the 76 questions that have an answer. It refused
41 and one failed. It refused 27 of the 30 questions without an answer.

Of the 41 refusals, 15 came from the search threshold. The model wrote no claim for
another 15. For the last 11, it wrote claims and Ask dropped them all for their quotes.

The questions were generated or written about product reviews. Masking can hide names
in both answers and references. A reference is the supplied answer, split into
sentences for questions about several reviews. The timings cover one processor
configuration and one writer model.

## Running

```sh
bash scripts/run_experiments.sh answers --fixture
bash scripts/run_experiments.sh answers --keep "$KEEP"
```

The fixture uses invented text and publishes nothing. For a measurement, give an
absolute path to an empty private folder outside any checkout and the data and model
folders. The runner removes its scratch database. Only the page, record and scores
go under `eval/results/answers/`. The scorer saves per-claim checks without the prose.
The private folder first gets all three rounds as the app wrote them, in `rounds/`, so
they survive a fault while scoring. Then it gets the first round's scorer files, the
sheet and its key. Keep these files together.

## Scoring by hand

Take the first 50 shown answers with a passing claim, or all if fewer, ordered by
SHA-256 of `feedback-answers-402:` followed by the question id. Give the reader only
`hand.csv`. For **supported**, do the quoted passages say what the claim says?
For **stated**, do the shown claims state the reference claim?

Judge only from the evidence on that row. Leave general knowledge out. Enter
`supported` when the evidence says so. Likelihood is insufficient. Use `cannot tell`
when the evidence concerns the subject but does not settle it. Otherwise enter
`not supported`. Notes are optional. Keep the other cells intact. Save as UTF-8
with commas or semicolons.

From `eval/`, run `python -m answers hand --private "$KEEP"`. This checks the inputs
and rows and writes `hand.jsonl` for shown. The two parts supply faithfulness and
answer correctness respectively. The command never replaces an existing file.
