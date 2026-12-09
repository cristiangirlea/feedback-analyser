# scorefiles

A Python library with a command-line runner. It scores prediction files against reference files,
compares the scores with a thresholds file, and builds a results page from the results.

An experiment is a design file, prediction files and a reference file. The package reads those
files and nothing else: it runs no model, uses no network, and never produces a prediction itself.
Judged measures of answers call a judge the caller supplies (see [The judge](#the-judge)); the
package scores what the answers hold and never writes, repairs or drops an answer.

Python 3.12 or newer. Dependencies: numpy and scikit-learn. Licence: MIT. The optional extra
`baseline` adds Ragas (see [The baseline extra](#the-baseline-extra)).

## Commands

```
scorefiles run DESIGN --out RESULTS [--judge-cache DIR] [--judge MODULE:ATTRIBUTE]
scorefiles gate RESULTS THRESHOLDS
scorefiles page RESULTS --out PAGE
scorefiles --version
```

`python -m scorefiles` is the same command.

| Command | What it does | Exit code |
| --- | --- | --- |
| `run` | Scores every system of the design and writes one results file (JSON). | 0 written; 2 an input is missing, malformed or inconsistent, and nothing is written |
| `gate` | Compares a results file with a thresholds file and prints one line per threshold. | 0 every threshold is met; 1 a threshold is not met, or names a measure or system that is not in the results; 2 a file is missing, empty, malformed or not a results file |
| `page` | Builds a results page (Markdown) from a results file alone. | 0 written; 2 the file is not a results file |

A usage error (an unknown command or option, a missing argument) also exits 2. Errors go to the
standard error stream as one line starting with `error:`. `gate` and `page` name the file as it was
given on the command line; `run` names the input file as the design writes it, and the id where
there is one. A fault of the program itself exits 3 with one line and no traceback.

`run` and `page` write their output to a temporary file beside it and rename it into place once
the write has succeeded, so a failed write leaves an existing output as it was and no partial file.

`run` takes `--judge-cache DIR` and `--judge MODULE:ATTRIBUTE` for a design with judged measures.
`--judge` imports the module (it must be importable, for example through `PYTHONPATH`) and takes
the judge object at that attribute; without it the run scores from the cache alone. A design with
judged measures and no `--judge-cache`, or `--judge` without `--judge-cache`, exits 2. A judge
that raises is a fault of the run, exit 3; the cache keeps every answer stored before it.

`gate` takes the thresholds path as an argument every time. There is no default thresholds file,
and no option or environment variable that skips or softens a comparison. Each output line is
`PASS` or `FAIL`, the system, the measure, the figure in the text the results file writes it in,
the comparison and the value, then the tolerance and the bound it gives. The value, the tolerance
and the bound are shown without trailing zeros; one that would need more than six zeros before or
after its digits is shown with an exponent, such as `1e-300`:

```
PASS candidate accuracy: 0.875 >= 0.8 (tolerance 0, effective bound 0.8)
FAIL candidate accuracy: 0.875 >= 0.88 (tolerance 0, effective bound 0.88) does not hold
PASS candidate accuracy: 0.875 >= 0.88 (tolerance 0.005, effective bound 0.875)
FAIL candidate coverage: the measure is not in the results
FAIL candidate refusal_precision: the figure is absent, 'no refused answer'
```

An absent figure (see [Answers](#answers)) fails every threshold on it, as a missing measure does.

## Files

All files are UTF-8. JSON is read strictly: a repeated key, `NaN` or `Infinity` is an error.

### Prediction and reference files

JSON Lines, one record per line, each with an `id` (a non-empty string) and the field of the task:

| Task | Reference record | Prediction record |
| --- | --- | --- |
| `classification` | `{"id": "a1", "label": "pos"}` | `{"id": "a1", "label": "neg"}` |
| `grouping` | `{"id": "a1", "group": "north"}` | `{"id": "a1", "group": "g7"}`, or `"group": null` for an unassigned item |
| `retrieval`, binary | `{"id": "q1", "relevant": ["d4", "d9"]}` | `{"id": "q1", "ranked": ["d9", "d2"]}` |
| `retrieval`, graded | `{"id": "q1", "relevant": {"d4": 3, "d9": 1}}` | the same as binary |

Ids are joined exactly. An id that is missing from a prediction file, is in it twice, or is not in
the reference file is an error that names the id and the file. No record is dropped. A blank line,
a field that is not listed above, or a missing field is an error. The order of lines does not
matter; results follow the order of the reference file.

The answers task reads other records; see [Answer files](#answer-files).

In retrieval, `ranked` lists ids from the first rank down and may be empty. An id twice in one
list is an error that names the query and the id. A reference record with an empty `relevant` is a
query with no answer. A grade is a whole number from 1 to 1000000.

Item ids are the caller's data and are copied into the results as they are.

### Design file

JSON. An unknown field anywhere in it is an error.

```json
{
  "format": 1,
  "name": "example",
  "task": "classification",
  "reference": "reference.jsonl",
  "systems": [
    {"name": "candidate", "predictions": "candidate.jsonl"},
    {"name": "previous", "predictions": "previous.jsonl"}
  ],
  "labels": ["neg", "neu", "pos"],
  "unknown_label": "error",
  "measures": ["macro_f1", "accuracy", "precision", "recall"],
  "bootstrap": {"seed": 7, "repeats": 1000},
  "comparisons": [{"system": "candidate", "baseline": "previous"}]
}
```

| Field | Meaning |
| --- | --- |
| `format` | 1. |
| `name` | The experiment's name, shown on the results page. |
| `task` | `classification`, `grouping`, `retrieval` or `answers`. |
| `reference`, `predictions` | Paths relative to the design file, with forward slashes. An absolute path or a `..` segment is an error, and so is a file that a symbolic link takes outside the design file's folder. |
| `systems` | One or more named prediction files, all scored against the same reference file. |
| `measures` | The measures to compute, from the task's list below. |
| `bootstrap` | `seed` (a whole number from 0 to 18446744073709551615, which is 2^64 - 1) and `repeats` (1 or more) for the intervals. |
| `comparisons` | Optional. Pairs of systems whose difference is computed, as `system` minus `baseline`. The same pair twice is an error. Not available for answers: each system's figures there cover its own set of answers, so two systems share no resamples. |
| `labels` | Classification only, required: the label set, two or more labels. |
| `unknown_label` | Classification only, optional: `error` (the default) or `wrong`. |
| `unassigned` | Grouping only, optional: `one_group` (the default) or `singletons`. |
| `k` | Retrieval only, required: the cut-off, 1 or more. |
| `relevance` | Retrieval only, required: `binary` or `graded`. |
| `corpus` | Answers only, required: the corpus file, a path like `reference`. |
| `judge` | Answers only: required when a judged measure is listed, refused otherwise. `identity` names the judge (it must equal the identity of the judge given to the run, and is part of every cache key) and `minimum_agreement` holds, for each judged measure listed, a number from 0 to 1, kept exactly as written through the results file to the page. The identity holds the model's name and version or the hash of its file, never a path, since it is copied into the results file and the page. It is the model's name, optionally followed by `@` and a version, then optionally words separated by whitespace for the version, the file hash or settings; each such word is made of letters, digits and `. _ : + = -`, and does not start with a drive prefix such as `C:`. Tabs, newlines and the other ASCII control characters are refused anywhere in it. A name with a slash, such as `org/model`, is read as a public model identifier, never as a path. A name that can be a path on one machine is refused: a leading `/` or `~`, any backslash, a drive prefix such as `C:`, or a `.` or `..` segment between slashes. |
| `hand_scores` | Answers only, optional, on a system: the hand-scores file of that system's answers. Only for a system scored by scorefiles, and only when a judged measure is listed. |
| `scorer` | Answers only, optional, on a system: `scorefiles` (the default) or `ragas` for the baseline column. A `ragas` system needs a judged measure. |

A field of another task is an unknown field.

An answers design:

```json
{
  "format": 1,
  "name": "answers",
  "task": "answers",
  "reference": "questions.jsonl",
  "corpus": "corpus.jsonl",
  "systems": [
    {"name": "candidate", "predictions": "answers.jsonl", "hand_scores": "hand.jsonl"},
    {"name": "baseline", "predictions": "answers.jsonl", "scorer": "ragas"}
  ],
  "measures": ["citation_validity", "refusal_precision", "refusal_recall", "faithfulness", "answer_correctness"],
  "judge": {"identity": "model-name 1.2 sha256:...", "minimum_agreement": {"faithfulness": 0.7, "answer_correctness": 0.7}},
  "bootstrap": {"seed": 7, "repeats": 1000}
}
```

### Answer files

JSON Lines, read like the files above: every line has an `id`, every answer has a reference line
and the other way round, and a field not listed here is an error.

| File | Record |
| --- | --- |
| Reference | `{"id": "q1", "question": "How was delivery?", "answerable": true, "reference_claims": ["Delivery was late."]}`. An answerable question has one or more reference claims; one that is not answerable has `[]`. |
| Answers (the predictions) | `{"id": "q1", "refused": false, "retrieved": ["c1", "c3"], "claims": [{"text": "Delivery was late.", "citations": [{"id": "c1", "quote": "arrived two days late"}]}]}`. `retrieved` lists the comment ids the writer saw, each once and each in the corpus. A refused answer has no claims. |
| Corpus | `{"id": "c1", "text": "The parcel arrived two days late."}` for every comment an answer may cite. |
| Hand scores | `{"id": "h1", "answer": "q1", "measure": "faithfulness", "index": 0, "verdict": "supported"}`. `id` names the line; `answer` is a reference id; `measure` is a judged measure of the design; `index` is the claim's place in the answer (faithfulness) or the reference claim's place in the reference (answer correctness), from 0; `verdict` is `supported`, `not supported` or `cannot tell`. The same answer, measure and index twice is an error, and so is a hand score with no judged item to match. |

A claim's text and a quote are any strings; a claim's text is not empty. An error names the file,
the id, and the claim by its place where there is one.

### Judge cache

One JSON file per judge call in the folder given to `run`, named by the call's key: the SHA-256 of
the canonical JSON (keys sorted, no spaces, non-ASCII written as escapes) of the judge identity,
the prompt template's version and the prompt. The file holds those three and the judge's raw
answer:

```json
{"answer": "supported", "identity": "model-name 1.2 sha256:...", "prompt": "...", "template_version": "faithfulness-1"}
```

Every judge call goes through the cache: a stored answer is used and the judge is not called, so
a second run with the same inputs makes no judge call. A new answer is written in full to a
temporary file in the same folder and then renamed onto its name in one step, so a reader sees a
whole entry or none, on any local file system. When two runs share a cache and ask the same thing
at once, both call the judge and the last to store wins; each run scores from its own answer. A
file that is not a valid entry, or whose content does not hash to its name, is an input error that
names it. A run with no judge reads the cache only: it checks every call of the package's own
prompts first and fails, before scoring anything and with nothing written, naming how many answers
are missing for each measure. The baseline's calls depend on earlier answers, so its missing calls are found as it
runs; the run still writes nothing.

The folder is the caller's to keep or delete; an entry is only ever replaced by a whole entry
for the same call.

### Thresholds file

```json
{
  "format": 1,
  "thresholds": [
    {"measure": "macro_f1", "comparison": ">=", "value": 0.8},
    {"measure": "recall:neg", "comparison": ">=", "value": 0.7, "tolerance": 0.01, "system": "candidate"}
  ]
}
```

`measure` is a measure name as written in the results file. `comparison` is `>=`, `>`, `<=` or
`<`. `system` is optional when the results hold one system and required when they hold several.

`value` is a number. `tolerance` is optional, a number of 0 or more, and 0 when left out: for `>=`
and `>` the effective bound is the value minus the tolerance, for `<=` and `<` the value plus the
tolerance. The tolerance and the effective bound are printed on every line.

The comparison is exact. Every number in the thresholds file and in the results file is read as
the decimal written there, never as a rounded float, and the figure's written value is compared
with the exact effective bound: a bound written as 0.75000000000000001 is not met by a figure of
0.75, and `>` is not met by a figure equal to the bound.

A number in a thresholds or a results file may have at most 1000 significant digits and at most
1100 characters, and the power of ten of its first digit must be from -400 to 308, which covers
every finite double; zero is held to the same exponents. A number beyond those bounds is malformed
input.

`format` must be the whole number 1. A file that is empty, is not valid JSON, has an empty
`thresholds` list, an unknown field, an unknown comparison, or a value or tolerance that is not a
number within those bounds (a boolean is not a number) exits 2. A threshold whose measure or system
is not in the results fails, so a file whose every entry is unknown exits 1.

### Results file

One JSON document per run. Classification, grouping and retrieval write format 1, described
first; answers write format 2, described after it. `gate` and `page` read both.

| Field | Holds |
| --- | --- |
| `format` | 1. |
| `package` | The package name and version. |
| `design` | The design's name, file name, SHA-256, task, measures and task options. |
| `bootstrap` | The method, the level (0.95), the seed, the repeats and the bit generator. |
| `inputs` | For each input file: its role, its system, its path as written in the design, its SHA-256 and its record count. |
| `counts` | The number of items and of systems. |
| `systems` | For each system: `measures` (name, `value`, `interval` with `low` and `high`, `n`, `status`), `counts` and `items` (one entry per id). |
| `comparisons` | For each pair: its `system` and its `baseline` as two fields, and per measure the `difference`, its `interval`, `interval_includes_zero`, `n` and `status`. |

`status` is `measured` for every figure this version writes. No absolute path, host name or user
name is written by the runner. The same inputs give the same bytes.

`gate` and `page` accept only this document, complete and consistent with itself; anything else
exits 2:

- Every field above is present with its type, `format` is the whole number 1, and there is no other
  field at any level. Numbers, whole numbers among them, are within the bounds given for the
  thresholds file, and the seed is in the range a design may use.
- The strings that the design and record readers require to be non-empty are non-empty here too:
  the design's name and file name, system names, labels, input paths, item ids, predicted labels,
  group names and the package version.
- The package name, the interval method, the level and the bit generator are the ones this package
  writes; hashes are 64 lower-case hexadecimal digits; option values are among those a design may
  use.
- The first input is the reference and has no system; each one after it is the predictions of the
  system at the same place in `systems`, and names it. Every record count equals the item count.
- No system is listed twice. Every system holds one item entry per item, with no id twice, and all
  systems hold the same ids in the same order.
- Every count a system states equals what its item entries give: the item count, the correct and
  outside-the-set counts and the confusion counts in classification, the group counts in grouping,
  the query counts in retrieval. An item's own fields agree with each other.
- Every system and every comparison lists exactly the figures of the design's measures, in the
  design's order, each with the number of items it was computed on.
- A comparison names two different systems of the results. It is identified by that pair: no pair
  is listed twice, and `a` against `b` is a different comparison from `b` against `a`.
- Each interval, compared as written, has its low end at or below its high end, and
  `interval_includes_zero` agrees with it. A figure is not required to lie inside its interval: a
  percentile interval does not guarantee that.

The readers check the form of a results document and that it agrees with itself where a count
states the size of a list; they do not score again. Per-item fields such as a predicted label or a
hit flag are not checked against the figures or against the design's options: the figures are what
`run` computed, and a document edited by hand can as easily change a figure.

#### Format 2: answers

The same fields as format 1 with `format` 2 and task `answers`, plus these differences:

- `judge`: `null` when the design lists no judged measure; otherwise the judge's `identity`, the
  version of each prompt template used (`templates`) and the design's `minimum_agreement`, each
  number written with the digits the design gave it.
- `design.options` is an empty object, and `comparisons` an empty list.
- `inputs`: the reference, then the corpus (role `corpus`, no system, one or more records), then
  for each system its answers (role `predictions`) and, if it has them, its hand scores (role
  `hand_scores`, named by the system).
- Each system has a `scorer`: `{"name": "scorefiles"}`, or for the baseline column the name
  `ragas`, its `version`, the cache `template` its calls are stored under, the
  `answer_correctness_weights` and the `contexts` it reads (`retrieved`).
- A figure is `measured` as in format 1, or `absent`: `value` and `interval` are `null`, `n` is 0
  and `reason` says why, such as `no refused answer`.
- Items: for scorefiles, per answer, `answerable`, `refused`, each claim's `check` (`passed` or
  the reason it failed), the judge's `verdict` and the `hand` verdict, the same two per reference
  claim, and the answer's `answer_correctness`; for ragas, `answerable`, `refused`,
  `passing_claims` and the score of each judged measure.

The readers check these as they check format 1: every count is recounted from the items, every
figure's `n` from the items it covers, a verdict appears exactly where the judge was asked, a hand
verdict only beside a judge verdict, and a figure is absent only when it covers no item (kappa
also when it is undefined). A ragas system's checked and agreement figures are always absent.

## Measures

In classification, grouping and retrieval a denominator of zero gives 0 throughout. In answers a
figure whose denominator is zero is absent, with the reason, and never 0.

### Classification

Computed with scikit-learn's functions over the declared label set.

| Measure | Name in results | Definition |
| --- | --- | --- |
| `precision` | `precision:<label>` for each label | Of the items given the label, the share whose reference is that label. |
| `recall` | `recall:<label>` for each label | Of the items whose reference is the label, the share given that label. |
| `macro_f1` | `macro_f1` | The unweighted mean over the declared labels of 2PR / (P + R). A label that appears nowhere counts as 0. |
| `accuracy` | `accuracy` | The share of items whose predicted label equals the reference label. |

The confusion counts (reference label, predicted label, count) are in the system's `counts`.

A reference label outside the label set is always an error. A predicted label outside the set is
an error unless the design says `"unknown_label": "wrong"`: then the item counts as wrong for its
reference label, adds to no declared label's predictions, and is counted in `outside_label_set`.

### Grouping

| Measure | Definition |
| --- | --- |
| `homogeneity` | 1 - H(reference given predicted) / H(reference), from scikit-learn. 1 when every predicted group holds one reference group. |
| `completeness` | 1 - H(predicted given reference) / H(predicted), from scikit-learn. 1 when every reference group lies in one predicted group. |
| `v_measure` | The harmonic mean of homogeneity and completeness, from scikit-learn. |
| `purity` | The sum over predicted groups of the size of the largest reference group inside each, divided by the number of items. An unassigned item is in no group and counts as wrong. |
| `unassigned_share` | The share of items whose predicted group is `null`. |

For the three entropy measures the design says how unassigned items are treated: `one_group` puts
them all in one extra group, `singletons` puts each in a group of its own.

### Retrieval

Computed from ids alone. Only the first `k` ids of a list count. In graded relevance an id in the
reference is relevant whatever its grade.

| Measure | Name in results | Definition |
| --- | --- | --- |
| `hit_rate` | `hit_rate@k` | The share of queries with an answer that have a relevant id among the first k. |
| `mrr` | `mrr@k` | The mean over queries with an answer of one over the rank of the first relevant id among the first k, or 0. |
| `ndcg` | `ndcg@k` | The mean over queries with an answer of DCG / ideal DCG. DCG is the sum over ranks 1 to k of gain / log2(rank + 1); the gain is the grade (1 for binary relevance, 0 for an id not in the reference). The ideal DCG is that of the reference's grades in descending order, cut at k. |
| `no_answer_returned_share` | `no_answer_returned_share` | Of the queries with no answer, the share whose list is not empty. |

Queries with no answer are left out of the first three measures, and queries with an answer out of
the last. A measure that is asked for and has no query to score is an error.

### Answers

The checks that need no model run on every claim, in this order, and a claim is reported with the
first that fails: `no_citation` (it cites nothing); `invented_citation` (a cited id is not in the
corpus); `not_retrieved` (a cited id is not in that answer's `retrieved`); `quote_not_found` (a
quote is empty or is not an exact substring of the cited comment: compared by code point, with no
normalisation and no case folding). A claim passes when every citation passes all four. The checks
count what the product's own checks would catch; they never change an answer.

| Measure | Figure | Over |
| --- | --- | --- |
| `citation_validity` | Passing claims over claims. | Answers with at least one claim, resampled by answer. |
| `refusal_precision` | The share of refused answers whose question is not answerable. | Refused answers. |
| `refusal_recall` | The share of questions that are not answerable that the system refused. | Questions that are not answerable. |
| `faithfulness` | Claims judged `supported` over claims judged; `cannot tell` and an unparsed answer count as not supported. | Answers with at least one claim that passed the checks, resampled by answer. |
| `answer_correctness` | The mean over answers of the reference claims the answer states over its reference claims. | Answers to answerable questions the system did not refuse. |

Each system's `counts` hold the answers, refused answers, answerable questions, claims, passing
claims, the count of each failure reason and the answers with at least one failing claim (the
count a run with the checks off would show), and for the judged measures the number judged and the
count of each verdict, `unparsed` included. `answer_correctness_answerable_refused` counts the
answerable questions the system refused, which answer correctness leaves out.

Faithfulness asks the judge once per passing claim, with the claim and the quotes it cites (not
the whole comments). Answer correctness asks once per reference claim of a covered answer, with
that reference claim and the answer's passing claims, whether the answer states it. A covered
answer with no passing claim states none of its reference claims and scores 0 with no call.
Failing claims never reach the judge.

Each judged measure also gives `<measure>:agreement` and `<measure>:kappa`: the judge's
agreement with the system's hand scores, over the hand-scored items matched to a judge verdict
(an unparsed answer is compared as `cannot tell`). Raw agreement is the share of matched items
with the same verdict; Cohen's kappa is (observed - chance) / (1 - chance) over the three
verdicts, with chance the sum over verdicts of the product of the two sides' shares. With no hand
scores both are absent. Kappa is absent when chance agreement is 1, and when it is 1 on any
resample: an interval over the other resamples would describe a different quantity.

The baseline column (`scorer: ragas`) holds Ragas' faithfulness and answer correctness for the
same answers: the question, the answer's passing claims joined by spaces, the texts of its
`retrieved` comments as contexts, and the reference claims joined by spaces as the reference. Its
figures are the mean over the answers it scored, over the same answers as ours; an answer Ragas
gives no score (no statements, or a judge answer it cannot parse) is left out and counted as
`unscored`. For answer correctness an answer with no passing claim scores 0 with no judge call, as
ours does, and an answer whose statement extraction comes back empty for the answer or the
reference is counted as `unscored`, never scored 1.

### Intervals

Every measured figure has a 95% percentile bootstrap interval over items: `repeats` resamples of the items
with replacement, the measure computed again on each, and the 2.5th and 97.5th percentiles taken
with linear interpolation between neighbouring values.

The resampled items are fixed by the seed and the number of items. They come from the raw 64-bit
output of numpy's `PCG64` bit generator seeded with the design's seed: each raw value below
2^64 mod n is skipped and every other one gives the index raw mod n, in stream order. numpy keeps
that raw stream the same across its releases and platforms, and none of its sampling functions is
used. The figures on each resample are floating-point results of numpy and scikit-learn, so equal
bytes in the results are checked for the pinned versions only.

A comparison is a paired bootstrap: both systems are computed on the same resamples, and the
interval is that of the difference. `interval_includes_zero` is true when the low end is at most 0
and the high end at least 0.

## Results page

`page` reads the results file only. The page shows the run (package version, design hash, seed,
repeats), the input files with their hashes, and for each system its figures with intervals, item
counts and status, and its counts. Figures are rounded to three decimal places, half to even on
the value as written in the results file, and the page says so. For a comparison whose interval includes zero the page says "did not establish a
difference"; otherwise it says "the interval excludes zero". That wording is read from the interval
itself. The builder writes no other wording about a figure.

Every string from the results file is shown in a code span, with a backslash, backtick, pipe, hash
sign, line break or other non-printing character written as a `\uXXXX` escape, so a name cannot
add a heading, a row or a line to the page.

An absent figure is shown as `absent` with its reason and no interval. For answers the page also
shows the judge's identity, the prompt template versions and each minimum agreement, and each
system's scorer. A judged figure is shown only when its agreement with the hand scores is
measured and at or above the design's minimum, compared as written; otherwise its row and its
counts are left out and one line says so, with the agreement (or the reason it is absent) and the
minimum:

```
Not published: `answer_correctness`, agreement with the hand scores 0.667, minimum 0.700.
```

A published judged figure has one line after the figure table that says how it is calculated:

```
Definition of `faithfulness`: supported claims over judged claims, pooled over all answers.
Definition of `answer_correctness`: the mean over covered answers of stated reference claims over reference claims.
```

The agreement and kappa figures themselves are always shown.

## The judge

A judge is any object with an `identity` (a string: the model's name and version or the hash of
its file, and anything else that changes its answers, never a path on one machine) that can be
called with a prompt string and returns a
string; `scorefiles.Judge` is that interface as a typing protocol. The package owns the prompt
templates (`faithfulness_prompt`, `correctness_prompt`), each with a version that is part of every
cache key, and reads the answer strictly: after trimming whitespace and case it must be exactly
`supported`, `not supported` or `cannot tell`; anything else is recorded as `unparsed`, counted,
and scored as `cannot tell`. The judge given to a run must have the identity the design names.

`ScriptedJudge(identity, table, default=None)` is a judge for tests and examples: it answers with
the answer of the first key of the table found in the prompt, else the default, else raises
`LookupError`, and keeps the prompts it received (`prompts`, `calls`).

The package imports no model client and opens no connection; the caller's judge does whatever it
does.

## The baseline extra

`pip install 'scorefiles[baseline]'` installs Ragas 0.4.4 (Apache-2.0). A system with
`"scorer": "ragas"` is then scored with Ragas' faithfulness and answer correctness, every call
going to the caller's judge through the same cache: the judge is wrapped as Ragas' text-generation
model, with one attempt per call, and Ragas' own prompts are cached under the template version
`ragas-0.4.4`. Answer correctness is weighted 1 for its factual part and 0 for its embedding part,
since the judge is the only model; the results record the weights. The adapter runs Ragas' prompts
through its own prompt step, which ends before Ragas builds a usage event: a scoring call sends no
event, makes no user id, writes no file outside the cache, and reads or changes no environment
variable, setting or cache of Ragas' analytics, so a host that uses Ragas elsewhere keeps its own
settings, also while calls overlap. Every Ragas step gets a callback manager with no handlers, so
nothing goes to a tracing or callback destination the host has configured.

Without the extra the package imports and works; a design with a `ragas` system is then an input
error that names the extra, raised before any judge call.

## Library

The same functions are importable: `run_design`, `to_json`, `compare`, `build_page`,
`format_figure`, `classification_scores`, `grouping_scores`, `hit_at_k`, `reciprocal_rank_at_k`,
`ndcg_at_k`, `mean_interval`, `paired_mean_difference`, `check_claim`, `parse_verdict`,
`faithfulness_prompt`, `correctness_prompt`, `cache_key`, `raw_agreement`, `cohen_kappa`, and the
classes `Judge`, `ScriptedJudge` and `JudgeCache`. `run_design(design, judge=None,
judge_cache=None)` takes the judge and the cache folder as arguments; without a judge it scores
from the cache alone. An unusable input file raises `InputError`. The retrieval functions raise
`ValueError` for an id ranked twice or a grade outside 1 to 1000000. The package is typed.

## Not built yet

- Thresholds on the difference between two systems.
- Comparisons between systems of an answers design.
