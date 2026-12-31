# Results: `masking sample`

Every figure on this page is read from the results file. Figures are rounded to three decimal places, half to even; the results file holds them unrounded. Counts, the seed and hashes are shown as stored. The status column says how a figure was obtained. A character that could break a table is written as an escape.

## Run

| Field | Value |
| --- | --- |
| Package | `scorefiles` `0.1.0` |
| Task | `classification` |
| Design file | `design.json` |
| Design file `sha256` | `3b8c8103270d5a8d96e9d66a0be2de8eb6e3da22b5bfc2f157ade66f95478ad7` |
| Items | 434 |
| Systems | 2 |
| Interval method | `percentile` bootstrap over items |
| Interval level | 0.950 |
| Repeats | 1000 |
| Seed | 402 |
| Bit generator | `PCG64` |
| `labels` | `NAME`, `WORD` |
| `unknown_label` | `wrong` |

## Input files

| Role | System | Path | Records | `sha256` |
| --- | --- | --- | --- | --- |
| `reference` |  | `reference.jsonl` | 434 | `342671303b2db9b8323cdb69d9ccafa3df0dc3df0c2e1146570711bb2cfe7b8c` |
| `predictions` | `default` | `default.jsonl` | 434 | `1510ee34d5b3bfa58a1bd131510ce7f9da5a37feb7b8077014d4981247a2fe51` |
| `predictions` | `lower` | `lower.jsonl` | 434 | `6a417105beebd1f18a343f33a876122dec5b0a1d41cdd82aa103ad0f1682c7f7` |

## System `default`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `recall:NAME` | 0.905 | 0.805 | 0.979 | 434 | `measured` |
| `recall:WORD` | 0.992 | 0.982 | 1.000 | 434 | `measured` |

| Count | Value |
| --- | --- |
| `items` | 434 |
| `correct` | 427 |
| `outside_label_set` | 7 |

| Reference | Predicted | Count |
| --- | --- | --- |
| `NAME` | `NAME` | 38 |
| `NAME` | `WORD` | 0 |
| `NAME` | none | 4 |
| `WORD` | `NAME` | 0 |
| `WORD` | `WORD` | 389 |
| `WORD` | none | 3 |

## System `lower`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `recall:NAME` | 0.952 | 0.877 | 1.000 | 434 | `measured` |
| `recall:WORD` | 0.992 | 0.982 | 1.000 | 434 | `measured` |

| Count | Value |
| --- | --- |
| `items` | 434 |
| `correct` | 429 |
| `outside_label_set` | 5 |

| Reference | Predicted | Count |
| --- | --- | --- |
| `NAME` | `NAME` | 40 |
| `NAME` | `WORD` | 0 |
| `NAME` | none | 2 |
| `WORD` | `NAME` | 0 |
| `WORD` | `WORD` | 389 |
| `WORD` | none | 3 |

## Difference: `lower` minus `default`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `recall:NAME` | 0.048 | 0.000 | 0.125 | 434 | `measured` | did not establish a difference |
| `recall:WORD` | 0.000 | 0.000 | 0.000 | 434 | `measured` | did not establish a difference |
