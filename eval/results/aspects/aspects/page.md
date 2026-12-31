# Results: `aspect sentiment`

Every figure on this page is read from the results file. Figures are rounded to three decimal places, half to even; the results file holds them unrounded. Counts, the seed and hashes are shown as stored. The status column says how a figure was obtained. A character that could break a table is written as an escape.

## Run

| Field | Value |
| --- | --- |
| Package | `scorefiles` `0.1.0` |
| Task | `classification` |
| Design file | `design.json` |
| Design file `sha256` | `6976e8ef8308d488fd2e4d382d3c6f81649e3f7f7e2ae140d263da5d181781a6` |
| Items | 2634 |
| Systems | 3 |
| Interval method | `percentile` bootstrap over items |
| Interval level | 0.950 |
| Repeats | 1000 |
| Seed | 402 |
| Bit generator | `PCG64` |
| `labels` | `positive`, `negative`, `neutral` |
| `unknown_label` | `wrong` |

## Input files

| Role | System | Path | Records | `sha256` |
| --- | --- | --- | --- | --- |
| `reference` |  | `reference.jsonl` | 2634 | `18245814f52d998a7c11f257ee9861fe7307dde2da0157ff9af04cdf6fadc8c8` |
| `predictions` | `clauses` | `clauses.jsonl` | 2634 | `682b0f91de54616c7466eb33b868c29c130b3ad2cbd2f9fe60e908fd62f04f33` |
| `predictions` | `sentences` | `sentences.jsonl` | 2634 | `c8ff9d79f1bfd252ddd2f8906b45ecdae59eb06be1f4ad1ec9521cc97a5660f3` |
| `predictions` | `language-model` | `language.jsonl` | 2634 | `d7e11d1c52f228ce3c29df9aa0c8d99586f4093b4c4756868cb072945bf612f6` |

## System `clauses`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `macro_f1` | 0.557 | 0.537 | 0.575 | 2634 | `measured` |
| `accuracy` | 0.556 | 0.537 | 0.574 | 2634 | `measured` |
| `precision:positive` | 0.582 | 0.550 | 0.614 | 2634 | `measured` |
| `precision:negative` | 0.545 | 0.507 | 0.588 | 2634 | `measured` |
| `precision:neutral` | 0.541 | 0.512 | 0.569 | 2634 | `measured` |
| `recall:positive` | 0.634 | 0.601 | 0.668 | 2634 | `measured` |
| `recall:negative` | 0.522 | 0.483 | 0.559 | 2634 | `measured` |
| `recall:neutral` | 0.520 | 0.490 | 0.549 | 2634 | `measured` |

| Count | Value |
| --- | --- |
| `items` | 2634 |
| `correct` | 1464 |
| `outside_label_set` | 0 |

| Reference | Predicted | Count |
| --- | --- | --- |
| `positive` | `positive` | 519 |
| `positive` | `negative` | 51 |
| `positive` | `neutral` | 249 |
| `positive` | none | 0 |
| `negative` | `positive` | 32 |
| `negative` | `negative` | 332 |
| `negative` | `neutral` | 272 |
| `negative` | none | 0 |
| `neutral` | `positive` | 340 |
| `neutral` | `negative` | 226 |
| `neutral` | `neutral` | 613 |
| `neutral` | none | 0 |

## System `sentences`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `macro_f1` | 0.487 | 0.468 | 0.506 | 2634 | `measured` |
| `accuracy` | 0.486 | 0.468 | 0.506 | 2634 | `measured` |
| `precision:positive` | 0.485 | 0.455 | 0.515 | 2634 | `measured` |
| `precision:negative` | 0.449 | 0.414 | 0.484 | 2634 | `measured` |
| `precision:neutral` | 0.523 | 0.489 | 0.560 | 2634 | `measured` |
| `recall:positive` | 0.647 | 0.614 | 0.682 | 2634 | `measured` |
| `recall:negative` | 0.531 | 0.493 | 0.570 | 2634 | `measured` |
| `recall:neutral` | 0.350 | 0.323 | 0.378 | 2634 | `measured` |

| Count | Value |
| --- | --- |
| `items` | 2634 |
| `correct` | 1281 |
| `outside_label_set` | 0 |

| Reference | Predicted | Count |
| --- | --- | --- |
| `positive` | `positive` | 530 |
| `positive` | `negative` | 110 |
| `positive` | `neutral` | 179 |
| `positive` | none | 0 |
| `negative` | `positive` | 101 |
| `negative` | `negative` | 338 |
| `negative` | `neutral` | 197 |
| `negative` | none | 0 |
| `neutral` | `positive` | 462 |
| `neutral` | `negative` | 304 |
| `neutral` | `neutral` | 413 |
| `neutral` | none | 0 |

## System `language-model`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `macro_f1` | 0.672 | 0.654 | 0.690 | 2634 | `measured` |
| `accuracy` | 0.667 | 0.649 | 0.686 | 2634 | `measured` |
| `precision:positive` | 0.669 | 0.639 | 0.700 | 2634 | `measured` |
| `precision:negative` | 0.619 | 0.584 | 0.652 | 2634 | `measured` |
| `precision:neutral` | 0.709 | 0.678 | 0.740 | 2634 | `measured` |
| `recall:positive` | 0.777 | 0.749 | 0.806 | 2634 | `measured` |
| `recall:negative` | 0.783 | 0.751 | 0.812 | 2634 | `measured` |
| `recall:neutral` | 0.528 | 0.499 | 0.557 | 2634 | `measured` |

| Count | Value |
| --- | --- |
| `items` | 2634 |
| `correct` | 1757 |
| `outside_label_set` | 0 |

| Reference | Predicted | Count |
| --- | --- | --- |
| `positive` | `positive` | 636 |
| `positive` | `negative` | 38 |
| `positive` | `neutral` | 145 |
| `positive` | none | 0 |
| `negative` | `positive` | 27 |
| `negative` | `negative` | 498 |
| `negative` | `neutral` | 111 |
| `negative` | none | 0 |
| `neutral` | `positive` | 287 |
| `neutral` | `negative` | 269 |
| `neutral` | `neutral` | 623 |
| `neutral` | none | 0 |

## Difference: `clauses` minus `sentences`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `macro_f1` | 0.070 | 0.053 | 0.086 | 2634 | `measured` | the interval excludes zero |
| `accuracy` | 0.069 | 0.052 | 0.086 | 2634 | `measured` | the interval excludes zero |
| `precision:positive` | 0.098 | 0.079 | 0.116 | 2634 | `measured` | the interval excludes zero |
| `precision:negative` | 0.096 | 0.069 | 0.121 | 2634 | `measured` | the interval excludes zero |
| `precision:neutral` | 0.017 | -0.007 | 0.041 | 2634 | `measured` | did not establish a difference |
| `recall:positive` | -0.013 | -0.042 | 0.014 | 2634 | `measured` | did not establish a difference |
| `recall:negative` | -0.009 | -0.042 | 0.023 | 2634 | `measured` | did not establish a difference |
| `recall:neutral` | 0.170 | 0.142 | 0.192 | 2634 | `measured` | the interval excludes zero |

## Difference: `clauses` minus `language-model`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `macro_f1` | -0.115 | -0.137 | -0.094 | 2634 | `measured` | the interval excludes zero |
| `accuracy` | -0.111 | -0.132 | -0.089 | 2634 | `measured` | the interval excludes zero |
| `precision:positive` | -0.087 | -0.114 | -0.064 | 2634 | `measured` | the interval excludes zero |
| `precision:negative` | -0.073 | -0.109 | -0.036 | 2634 | `measured` | the interval excludes zero |
| `precision:neutral` | -0.168 | -0.197 | -0.139 | 2634 | `measured` | the interval excludes zero |
| `recall:positive` | -0.143 | -0.172 | -0.113 | 2634 | `measured` | the interval excludes zero |
| `recall:negative` | -0.261 | -0.305 | -0.218 | 2634 | `measured` | the interval excludes zero |
| `recall:neutral` | -0.008 | -0.044 | 0.027 | 2634 | `measured` | did not establish a difference |
