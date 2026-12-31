# Results: `masking development`

Every figure on this page is read from the results file. Figures are rounded to three decimal places, half to even; the results file holds them unrounded. Counts, the seed and hashes are shown as stored. The status column says how a figure was obtained. A character that could break a table is written as an escape.

## Run

| Field | Value |
| --- | --- |
| Package | `scorefiles` `0.1.0` |
| Task | `classification` |
| Design file | `design.json` |
| Design file `sha256` | `75ddd264db355a56023b59c955e90a495d992e6f27de96fe659e685e2f7c1d18` |
| Items | 389 |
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
| `reference` |  | `reference.jsonl` | 389 | `2794dc788eae7fb89f0815ad89484622be69b0f216cd8c0777c9cf4cc5f4288e` |
| `predictions` | `default` | `default.jsonl` | 389 | `b30f20dd41700a2c74d41b03111842a63bbe5f729e747f9a0fa4d931153ef607` |
| `predictions` | `lower` | `lower.jsonl` | 389 | `2e210ebd72a2b73f5e26d252fa66add61d651145d42900aafbdd045e7874e7bd` |

## System `default`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `recall:NAME` | 0.833 | 0.682 | 0.962 | 389 | `measured` |
| `recall:WORD` | 0.997 | 0.992 | 1.000 | 389 | `measured` |

| Count | Value |
| --- | --- |
| `items` | 389 |
| `correct` | 384 |
| `outside_label_set` | 5 |

| Reference | Predicted | Count |
| --- | --- | --- |
| `NAME` | `NAME` | 20 |
| `NAME` | `WORD` | 0 |
| `NAME` | none | 4 |
| `WORD` | `NAME` | 0 |
| `WORD` | `WORD` | 364 |
| `WORD` | none | 1 |

## System `lower`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `recall:NAME` | 0.917 | 0.792 | 1.000 | 389 | `measured` |
| `recall:WORD` | 0.997 | 0.992 | 1.000 | 389 | `measured` |

| Count | Value |
| --- | --- |
| `items` | 389 |
| `correct` | 386 |
| `outside_label_set` | 3 |

| Reference | Predicted | Count |
| --- | --- | --- |
| `NAME` | `NAME` | 22 |
| `NAME` | `WORD` | 0 |
| `NAME` | none | 2 |
| `WORD` | `NAME` | 0 |
| `WORD` | `WORD` | 364 |
| `WORD` | none | 1 |

## Difference: `lower` minus `default`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `recall:NAME` | 0.083 | 0.000 | 0.211 | 389 | `measured` | did not establish a difference |
| `recall:WORD` | 0.000 | 0.000 | 0.000 | 389 | `measured` | did not establish a difference |
