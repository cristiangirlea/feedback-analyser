# Results: `sentiment robustness reviewed`

Every figure on this page is read from the results file. Figures are rounded to three decimal places, half to even; the results file holds them unrounded. Counts, the seed and hashes are shown as stored. The status column says how a figure was obtained. A character that could break a table is written as an escape.

## Run

| Field | Value |
| --- | --- |
| Package | `scorefiles` `0.1.0` |
| Task | `classification` |
| Design file | `design.json` |
| Design file `sha256` | `b458ca13ebba33e40e19d40e7aa4654bacdb29019f3f04cffc06002951d90b47` |
| Items | 40 |
| Systems | 1 |
| Interval method | `percentile` bootstrap over items |
| Interval level | 0.950 |
| Repeats | 1000 |
| Seed | 402 |
| Bit generator | `PCG64` |
| `labels` | `positive`, `negative`, `neutral` |
| `unknown_label` | `error` |

## Input files

| Role | System | Path | Records | `sha256` |
| --- | --- | --- | --- | --- |
| `reference` |  | `reference.jsonl` | 40 | `f650df8ce74d6bf8299ae3f6944c832faca02300ddebb8faa98028971b5f4276` |
| `predictions` | `classify` | `classify.jsonl` | 40 | `745964951c3653ae834c84f42b52a84781ff1af97ce558c13a014062f276efcc` |

## System `classify`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `macro_f1` | 0.582 | 0.404 | 0.727 | 40 | `measured` |
| `accuracy` | 0.575 | 0.425 | 0.725 | 40 | `measured` |
| `precision:positive` | 0.471 | 0.222 | 0.733 | 40 | `measured` |
| `precision:negative` | 0.692 | 0.411 | 0.929 | 40 | `measured` |
| `precision:neutral` | 0.600 | 0.273 | 0.889 | 40 | `measured` |
| `recall:positive` | 0.667 | 0.384 | 0.929 | 40 | `measured` |
| `recall:negative` | 0.474 | 0.222 | 0.692 | 40 | `measured` |
| `recall:neutral` | 0.667 | 0.333 | 1.000 | 40 | `measured` |

| Count | Value |
| --- | --- |
| `items` | 40 |
| `correct` | 23 |
| `outside_label_set` | 0 |

| Reference | Predicted | Count |
| --- | --- | --- |
| `positive` | `positive` | 8 |
| `positive` | `negative` | 3 |
| `positive` | `neutral` | 1 |
| `negative` | `positive` | 7 |
| `negative` | `negative` | 9 |
| `negative` | `neutral` | 3 |
| `neutral` | `positive` | 2 |
| `neutral` | `negative` | 1 |
| `neutral` | `neutral` | 6 |
