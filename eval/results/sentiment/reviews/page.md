# Results: `sentiment reviews`

Every figure on this page is read from the results file. Figures are rounded to three decimal places, half to even; the results file holds them unrounded. Counts, the seed and hashes are shown as stored. The status column says how a figure was obtained. A character that could break a table is written as an escape.

## Run

| Field | Value |
| --- | --- |
| Package | `scorefiles` `0.1.0` |
| Task | `classification` |
| Design file | `design.json` |
| Design file `sha256` | `7670deec9097a05371f1e87d5f86d20a29071c84b7be0b011477ba79ead33bc1` |
| Items | 1000 |
| Systems | 1 |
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
