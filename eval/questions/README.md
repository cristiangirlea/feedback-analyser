# Questions about feedback

Can a system find the reviews that answer a staff question, answer from that evidence and
decline when the corpus has no answer? This set supplies the questions, relevant review ids
and reference answers for that check.

The held-out part is kept in a private repository. For a run, a maintainer copies it to a folder
outside every checkout.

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

To run this step in the evaluation image, build it from the checkout root. Set
`DATA` to the absolute path of the data cache and `PRIVATE` to the absolute path of
the private folder. The experiment script removes its own image.

```sh
export MSYS_NO_PATHCONV=1
docker build --build-context evaluation=packages/evaluation --build-context themes=packages/themes \
  --build-context analyst=analyst -t fa-questions eval
docker run --rm --network none --user "$(id -u):$(id -g)" -v "$DATA:/data:ro" -v "$PRIVATE:/private" \
  fa-questions python -m questions corpus --data /data --private /private
docker image rm fa-questions
```

The title, line feed and body form the text. Keep the first occurrence of each non-blank text
of 200 to 1,000 code points inclusive. Sort by SHA-256 of the UTF-8 string
`feedback-questions-403:` followed by the review id. The first 2,000 go into `corpus.jsonl`
and the next 200 into `left-out.jsonl`. Each line holds an id and text. The command
shuffles each file independently with the platform's secure random source. The generator
uses line positions to choose reviews. Keep both files in the private folder until a new
set replaces this one, then publish them with the held-out part. No public file or command
output gives the order.

The command prints the counts and a reproducible SHA-256 for each group. Sort the records
by review id as strings and hash the compact UTF-8 JSON lines with sorted keys and a final
line feed on each line. The public manifest uses this hash for the corpus.

## Prepare the recipes

```sh
python -m questions recipes --private "$PRIVATE" \
  --endpoint "$ENDPOINT" --generator "$GENERATOR" "$GENERATOR_HASH" "$GENERATOR_FAMILY" \
  --judge-endpoint "$JUDGE_ENDPOINT" --judge "$JUDGE" "$JUDGE_HASH" "$JUDGE_FAMILY"
```

Supply the model ids, SHA-256 hashes of their files and distinct families. The three recipes
ask for 340 questions answered by one corpus review, 60 answered by a left-out review and
60 invented questions that four sampled corpus reviews cannot answer. The public recipe
seeds are 403 for answered, 404 for left-out and 405 for invented. Only the invented
recipe includes the unanswerable prompt and settings.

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
`rejects.jsonl`. Both sheet and build check the judged manifest against the bytes of
the recipe, its private corpus file and the judged data. The sheet keeps the first
question across the three kinds in recipe order, ignoring case and runs of white space.
It also keeps only the first question about each review: the public seed tells which
questions share one, so a second could be guessed from the first. It ranks other reviews by the sum of log corpus size over
document frequency for each distinct shared word. Ties follow review id order.

Read `check.csv`. Check the question, source, answer and quote against the five nearby
reviews. These exclude every review sampled for that question. Enter
`accept` or `reject` in `decision`. For an accepted answered question, put
any other supporting ids from those five in `also`. Reject an unanswered question if a
corpus review answers it. Reject a question that does not name its subject well enough to find
the review. Notes are optional. A decision belongs to the item id, which covers the kind,
question, document ids, answer and quote. A change to any of these requires a fresh decision.

```sh
python -m questions blind --private "$PRIVATE"
```

This draws 20 accepted generated questions with an answer and 10 without, and writes `blind.csv`.
Give it to a person who has not read `check.csv`: that is the recommended reader. A language model
can read it instead, if the published set says so. Each row has an opaque id and six shuffled corpus
reviews. Give an answer and the supporting ids in
`reviews`, separated by spaces or commas. Use `none` for an unanswered question and leave
the ids blank or enter `none`. Either column accepts any capitalisation of `none`. The sample
depends on the decisions: delete an unread `blind.csv` and draw it again after changing one.

Keep all ids and headers intact. The sheets
prefix formula-like cells with an apostrophe. Build reads the decisions and blind responses
against the original inputs. The sheets use UTF-8 with a byte order mark. Save as UTF-8
with commas or semicolons throughout.

## Build and verify

Write `written.jsonl` in the private folder. Each line has `kind` set to `several`, a
`question`, an `answer` and a `relevant` list of at least two distinct corpus ids.

```sh
python -m questions build --private "$PRIVATE"
git add gold/questions/development.jsonl gold/questions/held-out.json
python -m questions verify --private "$PRIVATE"
python -m questions verify
git commit -m "Add the checked question set"
```

Build reports blind agreement by kind. Agreement means the reader
named the source review for an answered question or found no answer for an unanswered
one. The exact count requires the full accepted set of ids and no others. Build requires
at least 100 questions with answers and 30 without. It makes a random 32-byte key once in `split.bin` and orders each
kind by HMAC-SHA-256 of the item id. The first half goes to development, with an odd remainder
in the held-out half. Keep the key and `held-out.jsonl` together. Existing outputs stop a
second build. Before the split, build refuses any question or answer over 20 characters
that occurs in another item's question or answer. It names every such pair, a written
item by its line, so a maintainer can reject or reword one.

The public folder defaults to `eval/gold/questions/`. Use the same `--out` for build and
verify to change it. Only `development.jsonl` and `held-out.json` belong in the repository.
The latter gives the seed, corpus and recipe hashes, counts per kind and sorted HMACs of
the held-out lines. Each digest covers compact UTF-8 JSON with sorted keys and a final line
feed. Quote offsets count code points from zero, with the end excluded.

Public verification checks the two files and passes before either exists. Private verification
also checks the split and digests. It compares the items of both parts as build does, then
searches every other file on disk, including untracked files that Git does not ignore. It
skips deleted files. It searches for held-out questions and answers over 20 characters as
plain text, JSON with or without ASCII escapes and CSV with doubled quotes. Both steps
ignore case and collapse white space. Verification reports matching ids.

## The first set

The models wrote 460 questions. The filters and the judge kept 375, and one question per review
left 349 to read. The rules for accepting were fixed before the first question was read, and
stayed the same when a second round of answered questions was written. That round's readers were
also told what the first had decided for themselves: a product type alone is enough when one
review fits it.

| Kind | Read | Accepted |
| --- | --- | --- |
| Answered by one review | 247 | 132 |
| About a left-out review | 46 | 28 |
| Invented | 56 | 33 |

The most common reasons for a rejection were a question too vague to lead to its review (89 of
156) and a wrong premise, such as a review's headline taken as the product's name (23). A language
model made these decisions.

Of 26 written questions that need several reviews, 21 were accepted. One language model wrote
them, and another reader, also a language model, checked each against the corpus.

The blind sample was drawn after all decisions were final, from the accepted questions only. A
language model read it, not a person. It was given each question and its six reviews, without the
source, the answer or the decision. It named exactly the accepted reviews for all 20 questions
with an answer and found no answer for the 10 without.

This agreement of 30 in 30 says only that a second model reads the accepted questions the same way.
It does not estimate how good the set is, and says nothing about the questions that were rejected.
The reader comes from the same maker as the model that judged the generated questions, so it is
not fully independent. A person's blind reading is still to be done.

## Limits

The five neighbours are a reading aid. Other reviews may also answer a question, including
an invented one. The blind sample measures agreement on named evidence, without judging prose.
Decisions in `check.csv` and blind answers count as reviewed when a language model made them. No
part of the first set has been labelled by a person.
A question that needs several reviews can share a review with another question, also across the
two parts.
Some questions name the public author, artist or subject of a product, as the reviews do.
The search covers the files present at the time of the check. It misses short
phrases, paraphrases and material in other revisions. These product reviews and generated
questions give no estimate of the mix of questions staff ask in practice.
