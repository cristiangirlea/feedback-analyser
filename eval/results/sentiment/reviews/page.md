# Results: `sentiment reviews`

Every figure on this page is read from the results file. Figures are rounded to three decimal places, half to even; the results file holds them unrounded. Counts, the seed and hashes are shown as stored. The status column says how a figure was obtained. A character that could break a table is written as an escape.

## Run

| Field | Value |
| --- | --- |
| Package | `scorefiles` `0.1.0` |
| Task | `classification` |
| Design file | `design.json` |
| Design file `sha256` | `047f6a534ea564e329b3ee29c01f3cc82a53e21fc4534974df2cc4ee1329bbd4` |
| Items | 1000 |
| Systems | 2 |
| Interval method | `percentile` bootstrap over items |
| Interval level | 0.950 |
| Repeats | 1000 |
| Seed | 402 |
| Bit generator | `PCG64` |
| `labels` | `positive`, `negative` |
| `unknown_label` | `wrong` |

## Input files

| Role | System | Path | Records | `sha256` |
| --- | --- | --- | --- | --- |
| `reference` |  | `reference.jsonl` | 1000 | `bbce3a556cdc0bb1d43ca23142dc3707fb99e4482329fde250364ff4200997f7` |
| `predictions` | `classify` | `classify.jsonl` | 1000 | `3b27eebb83d873afc52f7b1bbd85716191612671ceebf39d3a09120a5e82124c` |
| `predictions` | `language-model` | `language.jsonl` | 1000 | `b8bd1f6f85eee2646e67a486aff9911b826636c59335500a515bc8412183ac94` |

## System `classify`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `macro_f1` | 0.899 | 0.882 | 0.914 | 1000 | `measured` |
| `accuracy` | 0.854 | 0.833 | 0.874 | 1000 | `measured` |
| `precision:positive` | 0.942 | 0.919 | 0.962 | 1000 | `measured` |
| `precision:negative` | 0.959 | 0.940 | 0.977 | 1000 | `measured` |
| `recall:positive` | 0.872 | 0.843 | 0.902 | 1000 | `measured` |
| `recall:negative` | 0.836 | 0.801 | 0.867 | 1000 | `measured` |

| Count | Value |
| --- | --- |
| `items` | 1000 |
| `correct` | 854 |
| `outside_label_set` | 101 |

| Reference | Predicted | Count |
| --- | --- | --- |
| `positive` | `positive` | 436 |
| `positive` | `negative` | 18 |
| `positive` | none | 46 |
| `negative` | `positive` | 27 |
| `negative` | `negative` | 418 |
| `negative` | none | 55 |

## System `language-model`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `macro_f1` | 0.953 | 0.941 | 0.964 | 1000 | `measured` |
| `accuracy` | 0.929 | 0.912 | 0.943 | 1000 | `measured` |
| `precision:positive` | 0.979 | 0.964 | 0.990 | 1000 | `measured` |
| `precision:negative` | 0.979 | 0.966 | 0.991 | 1000 | `measured` |
| `recall:positive` | 0.916 | 0.891 | 0.939 | 1000 | `measured` |
| `recall:negative` | 0.942 | 0.920 | 0.960 | 1000 | `measured` |

| Count | Value |
| --- | --- |
| `items` | 1000 |
| `correct` | 929 |
| `outside_label_set` | 51 |

| Reference | Predicted | Count |
| --- | --- | --- |
| `positive` | `positive` | 458 |
| `positive` | `negative` | 10 |
| `positive` | none | 32 |
| `negative` | `positive` | 10 |
| `negative` | `negative` | 471 |
| `negative` | none | 19 |

## Difference: `classify` minus `language-model`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `macro_f1` | -0.054 | -0.070 | -0.039 | 1000 | `measured` | the interval excludes zero |
| `accuracy` | -0.075 | -0.096 | -0.056 | 1000 | `measured` | the interval excludes zero |
| `precision:positive` | -0.037 | -0.058 | -0.016 | 1000 | `measured` | the interval excludes zero |
| `precision:negative` | -0.020 | -0.039 | -0.002 | 1000 | `measured` | the interval excludes zero |
| `recall:positive` | -0.044 | -0.070 | -0.020 | 1000 | `measured` | the interval excludes zero |
| `recall:negative` | -0.106 | -0.139 | -0.076 | 1000 | `measured` | the interval excludes zero |
