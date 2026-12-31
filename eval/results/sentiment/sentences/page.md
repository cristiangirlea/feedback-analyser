# Results: `sentiment sentences`

Every figure on this page is read from the results file. Figures are rounded to three decimal places, half to even; the results file holds them unrounded. Counts, the seed and hashes are shown as stored. The status column says how a figure was obtained. A character that could break a table is written as an escape.

## Run

| Field | Value |
| --- | --- |
| Package | `scorefiles` `0.1.0` |
| Task | `classification` |
| Design file | `design.json` |
| Design file `sha256` | `519bc70ab014622496be5eaee39bfc09660016a550e460e56dc60df4449d12ae` |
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
| `reference` |  | `reference.jsonl` | 1000 | `744b69c2d4c7254bef42468ba61a8670fcbd8bf6d80ae06b3fb7930c83a6a689` |
| `predictions` | `classify` | `classify.jsonl` | 1000 | `4b250a4c3ca235256c20e65a0233935019325d905220e2f372eb80cbbed686ba` |
| `predictions` | `language-model` | `language.jsonl` | 1000 | `b5e4864fe603bc424994c5b829355d2d2ee8453acad402c659521f2063de8d3e` |

## System `classify`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `macro_f1` | 0.909 | 0.895 | 0.924 | 1000 | `measured` |
| `accuracy` | 0.852 | 0.829 | 0.873 | 1000 | `measured` |
| `precision:positive` | 0.982 | 0.969 | 0.993 | 1000 | `measured` |
| `precision:negative` | 0.968 | 0.952 | 0.984 | 1000 | `measured` |
| `recall:positive` | 0.866 | 0.835 | 0.894 | 1000 | `measured` |
| `recall:negative` | 0.838 | 0.804 | 0.870 | 1000 | `measured` |

| Count | Value |
| --- | --- |
| `items` | 1000 |
| `correct` | 852 |
| `outside_label_set` | 126 |

| Reference | Predicted | Count |
| --- | --- | --- |
| `positive` | `positive` | 433 |
| `positive` | `negative` | 14 |
| `positive` | none | 53 |
| `negative` | `positive` | 8 |
| `negative` | `negative` | 419 |
| `negative` | none | 73 |

## System `language-model`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `macro_f1` | 0.974 | 0.965 | 0.981 | 1000 | `measured` |
| `accuracy` | 0.961 | 0.949 | 0.972 | 1000 | `measured` |
| `precision:positive` | 0.984 | 0.972 | 0.994 | 1000 | `measured` |
| `precision:negative` | 0.990 | 0.980 | 0.998 | 1000 | `measured` |
| `recall:positive` | 0.960 | 0.942 | 0.976 | 1000 | `measured` |
| `recall:negative` | 0.962 | 0.946 | 0.978 | 1000 | `measured` |

| Count | Value |
| --- | --- |
| `items` | 1000 |
| `correct` | 961 |
| `outside_label_set` | 26 |

| Reference | Predicted | Count |
| --- | --- | --- |
| `positive` | `positive` | 480 |
| `positive` | `negative` | 5 |
| `positive` | none | 15 |
| `negative` | `positive` | 8 |
| `negative` | `negative` | 481 |
| `negative` | none | 11 |

## Difference: `classify` minus `language-model`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `macro_f1` | -0.064 | -0.080 | -0.050 | 1000 | `measured` | the interval excludes zero |
| `accuracy` | -0.109 | -0.131 | -0.088 | 1000 | `measured` | the interval excludes zero |
| `precision:positive` | -0.002 | -0.017 | 0.013 | 1000 | `measured` | did not establish a difference |
| `precision:negative` | -0.022 | -0.039 | -0.006 | 1000 | `measured` | the interval excludes zero |
| `recall:positive` | -0.094 | -0.123 | -0.066 | 1000 | `measured` | the interval excludes zero |
| `recall:negative` | -0.124 | -0.159 | -0.094 | 1000 | `measured` | the interval excludes zero |
