# Results: `sentiment sentences`

Every figure on this page is read from the results file. Figures are rounded to three decimal places, half to even; the results file holds them unrounded. Counts, the seed and hashes are shown as stored. The status column says how a figure was obtained. A character that could break a table is written as an escape.

## Run

| Field | Value |
| --- | --- |
| Package | `scorefiles` `0.1.0` |
| Task | `classification` |
| Design file | `design.json` |
| Design file `sha256` | `d645cb78ea93271b1ae1b5fd684658a09477627d0a2eee01ae7724de2f3b540e` |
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
| `reference` |  | `reference.jsonl` | 1000 | `744b69c2d4c7254bef42468ba61a8670fcbd8bf6d80ae06b3fb7930c83a6a689` |
| `predictions` | `classify` | `classify.jsonl` | 1000 | `4b250a4c3ca235256c20e65a0233935019325d905220e2f372eb80cbbed686ba` |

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
