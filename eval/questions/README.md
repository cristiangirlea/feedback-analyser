# Questions about feedback

Can a system find the reviews that answer a staff question, answer from that evidence and
decline when the corpus has no answer? This set supplies the questions, relevant review ids
and reference answers for that check.

A maintainer chooses an existing private folder outside every Git worktree. Keep it private
throughout, including the generator output, sheets, handwritten questions, held-out items and
split key. The commands below run from the evaluation folder with Python 3.10 or later. The
corpus step needs the Parquet reader in the evaluation image. Private verification needs Git
and a checkout. The commands make no network or model calls.

## Select the reviews

Use the verified [amazon_polarity test file](../../docs/data.md) in the data cache.

```sh
python -m questions corpus --data "$DATA" --private "$PRIVATE"
```

The title, line feed and body form the text. Keep the first occurrence of each non-blank text
of 200 to 1,000 code points inclusive. Sort by SHA-256 of the UTF-8 string
`feedback-questions-403:` followed by the review id. The first 2,000 go into `corpus.jsonl`
and the next 200 into `left-out.jsonl`. Each line holds an id and text. The command prints
the counts and file hashes.

## Prepare the recipes

```sh
python -m questions recipes --private "$PRIVATE" \
  --endpoint "$ENDPOINT" --generator "$GENERATOR" "$GENERATOR_HASH" "$GENERATOR_FAMILY" \
  --judge-endpoint "$JUDGE_ENDPOINT" --judge "$JUDGE" "$JUDGE_HASH" "$JUDGE_FAMILY"
```

Supply the model ids, SHA-256 hashes of their files and distinct families. The three recipes
ask for 220 questions answered by one corpus review, 60 answered by a left-out review and
60 invented questions that four sampled corpus reviews cannot answer.

A maintainer runs generation and judging separately. From the private folder, use the
following commands for each kind in turn, setting `KIND` to `answered`, `left-out` or
`invented`.

```sh
datagen run "$KIND.json" -o "$KIND"
datagen judge "$KIND.json" --in "$KIND" -o "$KIND-judged"
```

## Read the sheets

```sh
python -m questions sheet --private "$PRIVATE"
```

The command reads each judged folder's `data.jsonl` and counts judge refusals in
`rejects.jsonl`. It keeps the first question across the three kinds in recipe order, ignoring
case and runs of white space. It ranks other reviews by the sum of log corpus size over
document frequency for each distinct shared word. Ties follow review id order.

Read `blind.csv` first. The 30 rows mix 20 answered and 10 unanswered questions. Each has
an opaque id and six shuffled corpus reviews. Give an answer and the supporting ids in
`reviews`, separated by spaces or commas. Use `none` for an unanswered question and leave
the ids blank or enter `none`.

Then read `check.csv`. Check the question, source, answer and quote against the five nearby
reviews. Enter `accept` or `reject` in `decision`. For an accepted answered question, put
any other supporting ids from those five in `also`. Reject an unanswered question if a
corpus review answers it. Notes are optional. Keep all ids and headers intact. The sheets
prefix formula-like cells with an apostrophe. Build reads the decisions and blind responses
against the original inputs.

## Build and verify

Write `written.jsonl` in the private folder. Each line has `kind` set to `several`, a
`question`, an `answer` and a `relevant` list of at least two distinct corpus ids.

```sh
python -m questions build --private "$PRIVATE"
python -m questions verify --private "$PRIVATE"
python -m questions verify
```

Build reports blind agreement by kind among accepted rows. It requires at least 100 questions
with answers and 30 without. It makes a random 32-byte key once in `split.bin` and orders each
kind by HMAC-SHA-256 of the item id. The first half goes to development, with an odd remainder
in the held-out half. Keep the key and `held-out.jsonl` together. Existing outputs stop a
second build.

The public folder defaults to `eval/gold/questions/`. Use the same `--out` for build and
verify to change it. Only `development.jsonl` and `held-out.json` belong in the repository.
The latter gives the seed, corpus and recipe hashes, counts per kind and sorted HMACs of
the held-out lines. Each digest covers compact UTF-8 JSON with sorted keys and a final line
feed. Quote offsets count code points from zero, with the end excluded.

Public verification checks the two files and passes before either exists. Private verification
also checks the split and digests and searches tracked files for held-out questions and answers
over 20 characters, ignoring case and collapsing white space. It reports matching ids.

## Limits

The five neighbours are a reading aid. Other reviews may also answer a question, including
an invented one. The blind sample measures agreement on named evidence, without judging prose.
The search covers literal text in tracked files at the time of the check. It misses short
phrases, paraphrases and material in other revisions. These product reviews and generated
questions give no estimate of the mix of questions staff ask in practice.
