# Results: `masking synthetic`

Every figure on this page is read from the results file. Figures are rounded to three decimal places, half to even; the results file holds them unrounded. Counts, the seed and hashes are shown as stored. The status column says how a figure was obtained. A character that could break a table is written as an escape.

## Run

| Field | Value |
| --- | --- |
| Package | `scorefiles` `0.1.0` |
| Task | `classification` |
| Design file | `design.json` |
| Design file `sha256` | `1590acaa31cb438a2a86dba2aed22d9e3fe9fcf0c8b29bfdd236f8e5f1c95252` |
| Items | 2186 |
| Systems | 2 |
| Interval method | `percentile` bootstrap over items |
| Interval level | 0.950 |
| Repeats | 1000 |
| Seed | 402 |
| Bit generator | `PCG64` |
| `labels` | `EMAIL`, `PHONE`, `IP`, `CARD`, `IBAN`, `NAME`, `WORD` |
| `unknown_label` | `wrong` |

## Input files

| Role | System | Path | Records | `sha256` |
| --- | --- | --- | --- | --- |
| `reference` |  | `reference.jsonl` | 2186 | `f9a80c696992f20a9f692f4210fdc2a2269e7d51d730bac4aa9a86083d2ca73f` |
| `predictions` | `default` | `default.jsonl` | 2186 | `a56b78fdd9a652cbdc2fc6432d0e29d8d20f196c3c856570cb1eab1e0376a063` |
| `predictions` | `lower` | `lower.jsonl` | 2186 | `bc3fd95fb79d1af23840a48e58d976210f77d29813283b85df9e79d9e6bb25f9` |

## System `default`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `recall:EMAIL` | 1.000 | 1.000 | 1.000 | 2186 | `measured` |
| `recall:PHONE` | 1.000 | 1.000 | 1.000 | 2186 | `measured` |
| `recall:IP` | 1.000 | 1.000 | 1.000 | 2186 | `measured` |
| `recall:CARD` | 1.000 | 1.000 | 1.000 | 2186 | `measured` |
| `recall:IBAN` | 1.000 | 1.000 | 1.000 | 2186 | `measured` |
| `recall:NAME` | 0.800 | 0.694 | 0.897 | 2186 | `measured` |
| `recall:WORD` | 1.000 | 1.000 | 1.000 | 2186 | `measured` |

| Count | Value |
| --- | --- |
| `items` | 2186 |
| `correct` | 2174 |
| `outside_label_set` | 12 |

| Reference | Predicted | Count |
| --- | --- | --- |
| `EMAIL` | `EMAIL` | 60 |
| `EMAIL` | `PHONE` | 0 |
| `EMAIL` | `IP` | 0 |
| `EMAIL` | `CARD` | 0 |
| `EMAIL` | `IBAN` | 0 |
| `EMAIL` | `NAME` | 0 |
| `EMAIL` | `WORD` | 0 |
| `EMAIL` | none | 0 |
| `PHONE` | `EMAIL` | 0 |
| `PHONE` | `PHONE` | 60 |
| `PHONE` | `IP` | 0 |
| `PHONE` | `CARD` | 0 |
| `PHONE` | `IBAN` | 0 |
| `PHONE` | `NAME` | 0 |
| `PHONE` | `WORD` | 0 |
| `PHONE` | none | 0 |
| `IP` | `EMAIL` | 0 |
| `IP` | `PHONE` | 0 |
| `IP` | `IP` | 60 |
| `IP` | `CARD` | 0 |
| `IP` | `IBAN` | 0 |
| `IP` | `NAME` | 0 |
| `IP` | `WORD` | 0 |
| `IP` | none | 0 |
| `CARD` | `EMAIL` | 0 |
| `CARD` | `PHONE` | 0 |
| `CARD` | `IP` | 0 |
| `CARD` | `CARD` | 60 |
| `CARD` | `IBAN` | 0 |
| `CARD` | `NAME` | 0 |
| `CARD` | `WORD` | 0 |
| `CARD` | none | 0 |
| `IBAN` | `EMAIL` | 0 |
| `IBAN` | `PHONE` | 0 |
| `IBAN` | `IP` | 0 |
| `IBAN` | `CARD` | 0 |
| `IBAN` | `IBAN` | 60 |
| `IBAN` | `NAME` | 0 |
| `IBAN` | `WORD` | 0 |
| `IBAN` | none | 0 |
| `NAME` | `EMAIL` | 0 |
| `NAME` | `PHONE` | 0 |
| `NAME` | `IP` | 0 |
| `NAME` | `CARD` | 0 |
| `NAME` | `IBAN` | 0 |
| `NAME` | `NAME` | 48 |
| `NAME` | `WORD` | 0 |
| `NAME` | none | 12 |
| `WORD` | `EMAIL` | 0 |
| `WORD` | `PHONE` | 0 |
| `WORD` | `IP` | 0 |
| `WORD` | `CARD` | 0 |
| `WORD` | `IBAN` | 0 |
| `WORD` | `NAME` | 0 |
| `WORD` | `WORD` | 1826 |
| `WORD` | none | 0 |

## System `lower`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `recall:EMAIL` | 1.000 | 1.000 | 1.000 | 2186 | `measured` |
| `recall:PHONE` | 1.000 | 1.000 | 1.000 | 2186 | `measured` |
| `recall:IP` | 1.000 | 1.000 | 1.000 | 2186 | `measured` |
| `recall:CARD` | 1.000 | 1.000 | 1.000 | 2186 | `measured` |
| `recall:IBAN` | 1.000 | 1.000 | 1.000 | 2186 | `measured` |
| `recall:NAME` | 0.883 | 0.796 | 0.953 | 2186 | `measured` |
| `recall:WORD` | 1.000 | 1.000 | 1.000 | 2186 | `measured` |

| Count | Value |
| --- | --- |
| `items` | 2186 |
| `correct` | 2179 |
| `outside_label_set` | 7 |

| Reference | Predicted | Count |
| --- | --- | --- |
| `EMAIL` | `EMAIL` | 60 |
| `EMAIL` | `PHONE` | 0 |
| `EMAIL` | `IP` | 0 |
| `EMAIL` | `CARD` | 0 |
| `EMAIL` | `IBAN` | 0 |
| `EMAIL` | `NAME` | 0 |
| `EMAIL` | `WORD` | 0 |
| `EMAIL` | none | 0 |
| `PHONE` | `EMAIL` | 0 |
| `PHONE` | `PHONE` | 60 |
| `PHONE` | `IP` | 0 |
| `PHONE` | `CARD` | 0 |
| `PHONE` | `IBAN` | 0 |
| `PHONE` | `NAME` | 0 |
| `PHONE` | `WORD` | 0 |
| `PHONE` | none | 0 |
| `IP` | `EMAIL` | 0 |
| `IP` | `PHONE` | 0 |
| `IP` | `IP` | 60 |
| `IP` | `CARD` | 0 |
| `IP` | `IBAN` | 0 |
| `IP` | `NAME` | 0 |
| `IP` | `WORD` | 0 |
| `IP` | none | 0 |
| `CARD` | `EMAIL` | 0 |
| `CARD` | `PHONE` | 0 |
| `CARD` | `IP` | 0 |
| `CARD` | `CARD` | 60 |
| `CARD` | `IBAN` | 0 |
| `CARD` | `NAME` | 0 |
| `CARD` | `WORD` | 0 |
| `CARD` | none | 0 |
| `IBAN` | `EMAIL` | 0 |
| `IBAN` | `PHONE` | 0 |
| `IBAN` | `IP` | 0 |
| `IBAN` | `CARD` | 0 |
| `IBAN` | `IBAN` | 60 |
| `IBAN` | `NAME` | 0 |
| `IBAN` | `WORD` | 0 |
| `IBAN` | none | 0 |
| `NAME` | `EMAIL` | 0 |
| `NAME` | `PHONE` | 0 |
| `NAME` | `IP` | 0 |
| `NAME` | `CARD` | 0 |
| `NAME` | `IBAN` | 0 |
| `NAME` | `NAME` | 53 |
| `NAME` | `WORD` | 0 |
| `NAME` | none | 7 |
| `WORD` | `EMAIL` | 0 |
| `WORD` | `PHONE` | 0 |
| `WORD` | `IP` | 0 |
| `WORD` | `CARD` | 0 |
| `WORD` | `IBAN` | 0 |
| `WORD` | `NAME` | 0 |
| `WORD` | `WORD` | 1826 |
| `WORD` | none | 0 |

## Difference: `lower` minus `default`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `recall:EMAIL` | 0.000 | 0.000 | 0.000 | 2186 | `measured` | did not establish a difference |
| `recall:PHONE` | 0.000 | 0.000 | 0.000 | 2186 | `measured` | did not establish a difference |
| `recall:IP` | 0.000 | 0.000 | 0.000 | 2186 | `measured` | did not establish a difference |
| `recall:CARD` | 0.000 | 0.000 | 0.000 | 2186 | `measured` | did not establish a difference |
| `recall:IBAN` | 0.000 | 0.000 | 0.000 | 2186 | `measured` | did not establish a difference |
| `recall:NAME` | 0.083 | 0.020 | 0.164 | 2186 | `measured` | the interval excludes zero |
| `recall:WORD` | 0.000 | 0.000 | 0.000 | 2186 | `measured` | did not establish a difference |
