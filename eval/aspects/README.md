# E3 aspect sentiment

Is the polarity of each aspect right when the app cuts a comment into segments? Do the
clause rules help?

MAMS ATSA gives restaurant sentences, terms, offsets and polarities. It has no aspect
categories in this form, so there is no category score. Credit Jiang, Chen, Xu, Ao and
Yang, A Challenge Dataset and Effective Models for Aspect-Based Sentiment Analysis,
EMNLP-IJCNLP 2019. Keep the Apache-2.0 notice. See [data](../../docs/data.md) for the
licence and the limits on provenance.

Development uses train.xml. Only an explicit held-out run reads test.xml. Validation
is unused. Number sentences in file order from one, with ids such as train-1. Exclude
held-out texts present anywhere in train, then texts above the sentiment character
limit, blanks and exact repeats after the first in file order. Count each exclusion.
Take the lowest 1,000 SHA-256 hashes of the UTF-8 bytes of feedback-aspects-406:
followed by the id, or all eligible sentences when fewer qualify. The pinned test
file has only 500 sentences before exclusions. The record gives the number eligible
and the number selected. The fixture uses all its invented sentences.

Clauses and sentences use the app's segmenter with clause rules on and off respectively.
Classify each segment as written. A blank segment stops the run with its id. Each
aspect, numbered in XML order from one as sentence#number, takes the label of the
segment containing its first code point. The end offset is exclusive. A repeated term
keeps its own offsets. Count spans extending past that segment's end in separation.json.
Among sentences with both positive and negative aspects, count those with any positive
and negative pair in different segments. Report both counts and their ratio, or null
for a zero denominator. This measures separation of gold aspects, irrespective of
the labels predicted.

Compare negative, neutral and positive as written. Accuracy counts exact matches.
Precision and recall give the share of predictions and references of each class matched.
Macro F1 averages the three class F1 scores. The design subtracts sentences from clauses
and, when supplied, language-model from clauses. An outside label counts as wrong and
is counted. The paired 95% intervals resample aspects. Aspects within a sentence are
dependent, so the intervals are somewhat narrow. These figures cover the selected
restaurant sentences and do not estimate results for other kinds of feedback.

Cost gives wall seconds per 1,000 comments. Add segmentation and sentiment times
within each repeat and report the median of three followed by the first. Clauses
runs first, so its first time can include warming up. For the optional model
use its recorded request time once. The bridge's available processor count and memory
limit describe that worker only. These figures exclude preparation, scoring and container
startup. They do not measure throughput under concurrent app traffic.

## Preparing an optional language run

Use Python 3.10 or later on the maintainer's machine. The following commands take the
pinned development file and write the input outside the checkout. Use a fresh work
directory and set the variables for the local server, model name and model file digest.

```sh
python scripts/fetch_data.py fetch --only mams-atsa --file train.xml
python eval/experiments.py prepare aspects --data "${FEEDBACK_DATA_DIR:-eval/data}" --work "$WORK"
python eval/language.py aspects --input "$WORK/aspects/items.jsonl" --endpoint "$ENDPOINT" \
  --model "$MODEL" --file-sha256 "$SHA256" --out "$ANSWERS" --parallel 2
bash scripts/run_experiments.sh aspects --language "$ANSWERS"
```

After preparation the script checks the answer ids, input and answer hashes, prompt
and record before predicting. For held-out use, fetch test.xml too, pass --held-out to preparation and the run,
and use separate directories. The client sends one request per sentence with numbered
terms and offsets, without gold polarities. The endpoint is the base URL up to the
version prefix. The client appends /chat/completions. It accepts loopback only unless
the maintainer passes --allow-remote. The request asks for a JSON schema, temperature
zero, thinking off and at most 512 tokens. The timeout is 60 seconds. Connection
failures and HTTP 429 or 503 get up to three attempts. A malformed response or wrong
length gets one further request, then none for each aspect. The journal keeps completed
answers as they arrive. Resume with identical input, model, hash, prompt and settings.
The final aspects.jsonl follows input order. Its aspects.json record gives the model,
hashes, prompt version, settings, counts, token totals and request time. Keep these
files private. For sentiment the same client takes one text per row and returns one
label. Its input is the set's input.jsonl. Use a separate output directory per set and
rename sentiment.jsonl and sentiment.json to the set's name for the sentiment script.
