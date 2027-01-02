# Ask answers

Measured on 106 development questions about 2000 amazon_polarity test product reviews. Three rounds used one loaded corpus, vector search at 0.5441663484278704 and the writer Qwen3-4B-Instruct-2507-Q4_K_M.gguf. Round one gives 95% bootstrap intervals. Each fraction gives the numerator and denominator.

The writer used 4 threads and had a memory limit of 4294967296 bytes. The bridge could use 24 processors and had a limit of 2147483648 bytes.

| Round | System | Citation validity | Refusal precision | Refusal recall |
| --- | --- | --- | --- | --- |
| 1 | shown | 1.000000 [1.000000, 1.000000] (84/84) | 0.397059 [0.279412, 0.514706] (27/68) | 0.900000 [0.800000, 1.000000] (27/30) |
| 1 | written | 0.626866 [0.540711, 0.709409] (84/134) | 0.473684 [0.350877, 0.596491] (27/57) | 0.900000 [0.800000, 1.000000] (27/30) |
| 2 | shown | 1.000000 (84/84) | 0.397059 (27/68) | 0.900000 (27/30) |
| 2 | written | 0.626866 (84/134) | 0.473684 (27/57) | 0.900000 (27/30) |
| 3 | shown | 1.000000 (84/84) | 0.397059 (27/68) | 0.900000 (27/30) |
| 3 | written | 0.626866 (84/134) | 0.473684 (27/57) | 0.900000 (27/30) |

## Reader outcomes and claims

Times include search and cover answers, refusals and failures. Affected answers lost at least one claim that would have reached the reader with checks off.

| Round | Answers shown | Claims written | Affected answers | Median ms | Largest ms |
| --- | --- | --- | --- | --- | --- |
| 1 | 37 | 134 | 32 | 11697.5 | 57601 |
| 2 | 37 | 134 | 32 | 11531.0 | 57183 |
| 3 | 37 | 134 | 32 | 11622.5 | 63129 |

| Count | Reason | Round 1 | Round 2 | Round 3 |
| --- | --- | --- | --- | --- |
| Refusals | nothing_found | 0 | 0 | 0 |
| Refusals | below_threshold | 35 | 35 | 35 |
| Refusals | no_claims | 33 | 33 | 33 |
| Failures | model_slow | 0 | 0 | 0 |
| Failures | model_refused | 0 | 0 | 0 |
| Failures | model_invalid_answer | 1 | 1 | 1 |
| Claims dropped | invalid_quote | 50 | 50 | 50 |
| Claims dropped | blank_claim | 0 | 0 | 0 |
| Claims dropped | no_citation | 0 | 0 | 0 |
| Claims dropped | unknown_key | 0 | 0 | 0 |

| Rounds | Changed outcome | Changed shown text |
| --- | --- | --- |
| 1 to 2 | 0 | 0 |
| 2 to 3 | 0 | 0 |
| 1 to 3 | 0 | 0 |

# Results: `Ask answers`

Every figure on this page is read from the results file. Figures are rounded to three decimal places, half to even; the results file holds them unrounded. Counts, the seed and hashes are shown as stored. The status column says how a figure was obtained. A character that could break a table is written as an escape.

## Run

| Field | Value |
| --- | --- |
| Package | `scorefiles` `0.1.0` |
| Task | `answers` |
| Design file | `design.json` |
| Design file `sha256` | `feb6a5156e5ac279439a7e62dc4f957990a10ada573067b7aa7ceed82a6d80c2` |
| Items | 106 |
| Systems | 2 |
| Interval method | `percentile` bootstrap over items |
| Interval level | 0.950 |
| Repeats | 1000 |
| Seed | 402 |
| Bit generator | `PCG64` |

## Input files

| Role | System | Path | Records | `sha256` |
| --- | --- | --- | --- | --- |
| `reference` |  | `reference.jsonl` | 106 | `33fa50162a38bae64b2219a9d106eb7706a6ff116c59e45ff755fc6d743f521e` |
| `corpus` |  | `corpus.jsonl` | 2000 | `864c2ed462590a09f61dcfebaaff106812ca2e94d7142fa4aab9502f75ab32f9` |
| `predictions` | `shown` | `shown.jsonl` | 106 | `a335b87d37b5f8da9a9d0c3454171238a6834b82cbc36e50dada939f47f36e8a` |
| `predictions` | `written` | `written.jsonl` | 106 | `c1beef7c5e65d8d6a3f18d11bea6b6a36464daa25e08ea290b9ba9b3b99562ba` |

## System `shown`

| Scorer | Value |
| --- | --- |
| `name` | `scorefiles` |

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `citation_validity` | 1.000 | 1.000 | 1.000 | 37 | `measured` |
| `refusal_precision` | 0.397 | 0.279 | 0.515 | 68 | `measured` |
| `refusal_recall` | 0.900 | 0.800 | 1.000 | 30 | `measured` |

| Count | Value |
| --- | --- |
| `answers` | 106 |
| `refused` | 68 |
| `answerable` | 76 |
| `claims` | 84 |
| `passing_claims` | 84 |
| `no_citation` | 0 |
| `invented_citation` | 0 |
| `not_retrieved` | 0 |
| `quote_not_found` | 0 |
| `answers_with_failing_claim` | 0 |

## System `written`

| Scorer | Value |
| --- | --- |
| `name` | `scorefiles` |

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `citation_validity` | 0.627 | 0.541 | 0.709 | 48 | `measured` |
| `refusal_precision` | 0.474 | 0.351 | 0.596 | 57 | `measured` |
| `refusal_recall` | 0.900 | 0.800 | 1.000 | 30 | `measured` |

| Count | Value |
| --- | --- |
| `answers` | 106 |
| `refused` | 57 |
| `answerable` | 76 |
| `claims` | 134 |
| `passing_claims` | 84 |
| `no_citation` | 0 |
| `invented_citation` | 0 |
| `not_retrieved` | 0 |
| `quote_not_found` | 50 |
| `answers_with_failing_claim` | 32 |
