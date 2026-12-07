# scorefiles

A Python library with a command-line runner. It scores prediction files against reference files,
compares the scores with a thresholds file, and builds a results page from the results.

An experiment is a design file, prediction files and a reference file. The package reads those
files and nothing else: it runs no model, uses no network, and never produces a prediction itself.

Python 3.12 or newer. Dependencies: numpy and scikit-learn. Licence: MIT.

## Commands

```
scorefiles run DESIGN --out RESULTS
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
```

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
| `task` | `classification`, `grouping` or `retrieval`. |
| `reference`, `predictions` | Paths relative to the design file, with forward slashes. An absolute path or a `..` segment is an error, and so is a file that a symbolic link takes outside the design file's folder. |
| `systems` | One or more named prediction files, all scored against the same reference file. |
| `measures` | The measures to compute, from the task's list below. |
| `bootstrap` | `seed` (a whole number from 0 to 18446744073709551615, which is 2^64 - 1) and `repeats` (1 or more) for the intervals. |
| `comparisons` | Optional. Pairs of systems whose difference is computed, as `system` minus `baseline`. The same pair twice is an error. |
| `labels` | Classification only, required: the label set, two or more labels. |
| `unknown_label` | Classification only, optional: `error` (the default) or `wrong`. |
| `unassigned` | Grouping only, optional: `one_group` (the default) or `singletons`. |
| `k` | Retrieval only, required: the cut-off, 1 or more. |
| `relevance` | Retrieval only, required: `binary` or `graded`. |

A field of another task is an unknown field.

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

One JSON document per run:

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

## Measures

A denominator of zero gives 0 throughout.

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

### Intervals

Every figure has a 95% percentile bootstrap interval over items: `repeats` resamples of the items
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

## Library

The same functions are importable: `run_design`, `to_json`, `compare`, `build_page`,
`format_figure`, `classification_scores`, `grouping_scores`, `hit_at_k`, `reciprocal_rank_at_k`,
`ndcg_at_k`, `mean_interval`, `paired_mean_difference`. An unusable input file raises
`InputError`. The retrieval functions raise `ValueError` for an id ranked twice or a grade outside
1 to 1000000. The package is typed.

## Not built yet

- Answer checks: citation validity, quote exactness, refusal precision and recall.
- Judged measures and the cache of judge calls.
- The adapter for a baseline's judged measures, as an optional extra.
- Thresholds on the difference between two systems.
