# Ask retrieval

Measured on held-out data.
Fused uses the deciding score of vector, so both refuse the same questions.

## Questions with refusal

| System | Hit rate at 10 >= 0.72 | Returned share <= 1/3 | Bar met |
| --- | --- | --- | --- |
| keyword | 0.909091 | 0.967742 | no |
| vector | 0.740260 | 0.354839 | no |
| fused | 0.766234 | 0.354839 | no |
| fused-rerank | 0.714286 | 0.419355 | no |
| vector-first | 0.805195 | 0.516129 | no |
| fused-first | 0.818182 | 0.516129 | no |

## Slowest search

Milliseconds for one question, the largest of the three runs.

| System | questions | claims |
| --- | --- | --- |
| keyword | 317 | 994 |
| vector | 514 | 495 |
| fused | 703 | 1298 |
| fused-rerank | 10952 | 2208 |
| vector-first | 113 | 185 |
| fused-first | 558 | 1388 |

Held-out questions cannot be rerun item by item from the published files.

## Default rule

Hit rate at 10 uses the lower end of the paired 95% interval against vector.

| System | Questions > 0 | Claims > 0 | Returned share <= vector | Hit rate at 10 | Qualifies |
| --- | --- | --- | --- | --- | --- |
| fused | 0.0 (False) | -0.021276595744680882 (False) | 0.3548387096774194 <= 0.3548387096774194 (True) | 0.7662337662337663 | no |
| fused-rerank | -0.1298701298701299 (False) | -0.05319148936170215 (False) | 0.41935483870967744 <= 0.3548387096774194 (False) | 0.7142857142857143 | no |

Default mode: vector. Of two that qualify, the higher hit rate wins and a tie goes to fused.

The rule was changed after the development results were seen and before any held-out run; the design notes say how.

# Results: `Questions with refusal`

Every figure on this page is read from the results file. Figures are rounded to three decimal places, half to even; the results file holds them unrounded. Counts, the seed and hashes are shown as stored. The status column says how a figure was obtained. A character that could break a table is written as an escape.

## Run

| Field | Value |
| --- | --- |
| Package | `scorefiles` `0.1.0` |
| Task | `retrieval` |
| Design file | `questions.json` |
| Design file `sha256` | `90319e4e2307142639f044912af14f5388a4040b9af5a18b28b10af64d8c6eba` |
| Items | 108 |
| Systems | 6 |
| Interval method | `percentile` bootstrap over items |
| Interval level | 0.950 |
| Repeats | 1000 |
| Seed | 402 |
| Bit generator | `PCG64` |
| `k` | 10 |
| `relevance` | `binary` |

## Input files

| Role | System | Path | Records | `sha256` |
| --- | --- | --- | --- | --- |
| `reference` |  | `reference.jsonl` | 108 | `0c617d43e2e171dfdfe1ce18473f773a0434bfab951a653ac016d9da8990cb0a` |
| `predictions` | `keyword` | `keyword.jsonl` | 108 | `293f615c637f1bdd1dc8163ad44b4eeeb28e8611a9d1c8a2a3ab58eafeb56d91` |
| `predictions` | `vector` | `vector.jsonl` | 108 | `9b86e1e58c018025fc13dd851a40aacf85418ae05cedcce751704b75e5cb341c` |
| `predictions` | `fused` | `fused.jsonl` | 108 | `9462d9614ef0277600ee00c4211fa3da6d9c880b767494274a3367bd54d06426` |
| `predictions` | `fused-rerank` | `fused-rerank.jsonl` | 108 | `e0878514a7d0ef480e7ac4188df7073220b11997e7742a3d8fbc1b92b616ce94` |
| `predictions` | `vector-first` | `vector-first.jsonl` | 108 | `5c2b3d7f6c8ccce985983a2d5719c34ec39d4e33ed7846f3e3673a8a1f132d4c` |
| `predictions` | `fused-first` | `fused-first.jsonl` | 108 | `866e16f4ddbd9426fa6dbe3a6a71324419b4863a1263694af69d1d79925d4a25` |

## System `keyword`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.909 | 0.831 | 0.974 | 77 | `measured` |
| `mrr@10` | 0.832 | 0.755 | 0.909 | 77 | `measured` |
| `ndcg@10` | 0.832 | 0.761 | 0.902 | 77 | `measured` |
| `no_answer_returned_share` | 0.968 | 0.903 | 1.000 | 31 | `measured` |

| Count | Value |
| --- | --- |
| `queries` | 108 |
| `answerable` | 77 |
| `no_answer` | 31 |
| `no_answer_returned` | 30 |
| `empty_lists` | 1 |

## System `vector`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.740 | 0.636 | 0.831 | 77 | `measured` |
| `mrr@10` | 0.690 | 0.592 | 0.788 | 77 | `measured` |
| `ndcg@10` | 0.694 | 0.598 | 0.792 | 77 | `measured` |
| `no_answer_returned_share` | 0.355 | 0.194 | 0.516 | 31 | `measured` |

| Count | Value |
| --- | --- |
| `queries` | 108 |
| `answerable` | 77 |
| `no_answer` | 31 |
| `no_answer_returned` | 11 |
| `empty_lists` | 37 |

## System `fused`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.766 | 0.675 | 0.857 | 77 | `measured` |
| `mrr@10` | 0.726 | 0.625 | 0.820 | 77 | `measured` |
| `ndcg@10` | 0.726 | 0.632 | 0.816 | 77 | `measured` |
| `no_answer_returned_share` | 0.355 | 0.194 | 0.516 | 31 | `measured` |

| Count | Value |
| --- | --- |
| `queries` | 108 |
| `answerable` | 77 |
| `no_answer` | 31 |
| `no_answer_returned` | 11 |
| `empty_lists` | 37 |

## System `fused-rerank`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.714 | 0.610 | 0.818 | 77 | `measured` |
| `mrr@10` | 0.686 | 0.581 | 0.786 | 77 | `measured` |
| `ndcg@10` | 0.681 | 0.577 | 0.782 | 77 | `measured` |
| `no_answer_returned_share` | 0.419 | 0.258 | 0.581 | 31 | `measured` |

| Count | Value |
| --- | --- |
| `queries` | 108 |
| `answerable` | 77 |
| `no_answer` | 31 |
| `no_answer_returned` | 13 |
| `empty_lists` | 38 |

## System `vector-first`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.805 | 0.714 | 0.896 | 77 | `measured` |
| `mrr@10` | 0.755 | 0.667 | 0.844 | 77 | `measured` |
| `ndcg@10` | 0.757 | 0.670 | 0.846 | 77 | `measured` |
| `no_answer_returned_share` | 0.516 | 0.355 | 0.677 | 31 | `measured` |

| Count | Value |
| --- | --- |
| `queries` | 108 |
| `answerable` | 77 |
| `no_answer` | 31 |
| `no_answer_returned` | 16 |
| `empty_lists` | 27 |

## System `fused-first`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.818 | 0.727 | 0.896 | 77 | `measured` |
| `mrr@10` | 0.778 | 0.687 | 0.862 | 77 | `measured` |
| `ndcg@10` | 0.777 | 0.688 | 0.860 | 77 | `measured` |
| `no_answer_returned_share` | 0.516 | 0.355 | 0.677 | 31 | `measured` |

| Count | Value |
| --- | --- |
| `queries` | 108 |
| `answerable` | 77 |
| `no_answer` | 31 |
| `no_answer_returned` | 16 |
| `empty_lists` | 27 |

## Difference: `keyword` minus `vector`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.169 | 0.065 | 0.273 | 77 | `measured` | the interval excludes zero |
| `mrr@10` | 0.142 | 0.034 | 0.241 | 77 | `measured` | the interval excludes zero |
| `ndcg@10` | 0.138 | 0.034 | 0.231 | 77 | `measured` | the interval excludes zero |
| `no_answer_returned_share` | 0.613 | 0.452 | 0.775 | 31 | `measured` | the interval excludes zero |

## Difference: `fused` minus `vector`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.026 | 0.000 | 0.065 | 77 | `measured` | did not establish a difference |
| `mrr@10` | 0.035 | -0.014 | 0.085 | 77 | `measured` | did not establish a difference |
| `ndcg@10` | 0.032 | -0.006 | 0.072 | 77 | `measured` | did not establish a difference |
| `no_answer_returned_share` | 0.000 | 0.000 | 0.000 | 31 | `measured` | did not establish a difference |

## Difference: `fused-rerank` minus `vector`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | -0.026 | -0.130 | 0.091 | 77 | `measured` | did not establish a difference |
| `mrr@10` | -0.004 | -0.100 | 0.095 | 77 | `measured` | did not establish a difference |
| `ndcg@10` | -0.013 | -0.109 | 0.085 | 77 | `measured` | did not establish a difference |
| `no_answer_returned_share` | 0.065 | -0.065 | 0.226 | 31 | `measured` | did not establish a difference |

## Difference: `vector` minus `vector-first`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | -0.065 | -0.143 | 0.000 | 77 | `measured` | did not establish a difference |
| `mrr@10` | -0.065 | -0.140 | -0.002 | 77 | `measured` | the interval excludes zero |
| `ndcg@10` | -0.062 | -0.133 | 0.001 | 77 | `measured` | did not establish a difference |
| `no_answer_returned_share` | -0.161 | -0.323 | -0.032 | 31 | `measured` | the interval excludes zero |

## Difference: `fused` minus `fused-first`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | -0.052 | -0.130 | 0.026 | 77 | `measured` | did not establish a difference |
| `mrr@10` | -0.052 | -0.118 | 0.010 | 77 | `measured` | did not establish a difference |
| `ndcg@10` | -0.051 | -0.118 | 0.012 | 77 | `measured` | did not establish a difference |
| `no_answer_returned_share` | -0.161 | -0.323 | -0.032 | 31 | `measured` | the interval excludes zero |

# Results: `Questions ranking alone`

Every figure on this page is read from the results file. Figures are rounded to three decimal places, half to even; the results file holds them unrounded. Counts, the seed and hashes are shown as stored. The status column says how a figure was obtained. A character that could break a table is written as an escape.

## Run

| Field | Value |
| --- | --- |
| Package | `scorefiles` `0.1.0` |
| Task | `retrieval` |
| Design file | `ranking.json` |
| Design file `sha256` | `a791198c0a80419f10b96547db29120359dd2f258320eeaa7ac74bbb90a116ed` |
| Items | 108 |
| Systems | 6 |
| Interval method | `percentile` bootstrap over items |
| Interval level | 0.950 |
| Repeats | 1000 |
| Seed | 402 |
| Bit generator | `PCG64` |
| `k` | 10 |
| `relevance` | `binary` |

## Input files

| Role | System | Path | Records | `sha256` |
| --- | --- | --- | --- | --- |
| `reference` |  | `reference.jsonl` | 108 | `0c617d43e2e171dfdfe1ce18473f773a0434bfab951a653ac016d9da8990cb0a` |
| `predictions` | `keyword` | `keyword.jsonl` | 108 | `293f615c637f1bdd1dc8163ad44b4eeeb28e8611a9d1c8a2a3ab58eafeb56d91` |
| `predictions` | `vector` | `vector.jsonl` | 108 | `e91524c581bcd6b7dbe4c19d05d075626593ae5559e71284a70813c4b2e423ab` |
| `predictions` | `fused` | `fused.jsonl` | 108 | `1a88e8229e91f222e520ae2c2baed4a1c12669a24c5f62e22746222e3668d0f3` |
| `predictions` | `fused-rerank` | `fused-rerank.jsonl` | 108 | `4c75271eef632796be4b224f6f874b529a126ad97569be212b3228bd6db0482e` |
| `predictions` | `vector-first` | `vector-first.jsonl` | 108 | `944eb25685fbe9730376d5bfd35582a19c42d67879d24343bda9d68fcc51bb07` |
| `predictions` | `fused-first` | `fused-first.jsonl` | 108 | `532d12ddb0282e0da2087295e4e5b7b6fec8e783d75e74eb641a80b0799527d6` |

## System `keyword`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.909 | 0.831 | 0.974 | 77 | `measured` |
| `mrr@10` | 0.832 | 0.755 | 0.909 | 77 | `measured` |
| `ndcg@10` | 0.832 | 0.761 | 0.902 | 77 | `measured` |
| `no_answer_returned_share` | 0.968 | 0.903 | 1.000 | 31 | `measured` |

| Count | Value |
| --- | --- |
| `queries` | 108 |
| `answerable` | 77 |
| `no_answer` | 31 |
| `no_answer_returned` | 30 |
| `empty_lists` | 1 |

## System `vector`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.961 | 0.909 | 1.000 | 77 | `measured` |
| `mrr@10` | 0.883 | 0.816 | 0.940 | 77 | `measured` |
| `ndcg@10` | 0.887 | 0.824 | 0.939 | 77 | `measured` |
| `no_answer_returned_share` | 1.000 | 1.000 | 1.000 | 31 | `measured` |

| Count | Value |
| --- | --- |
| `queries` | 108 |
| `answerable` | 77 |
| `no_answer` | 31 |
| `no_answer_returned` | 31 |
| `empty_lists` | 0 |

## System `fused`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.974 | 0.935 | 1.000 | 77 | `measured` |
| `mrr@10` | 0.907 | 0.845 | 0.953 | 77 | `measured` |
| `ndcg@10` | 0.914 | 0.861 | 0.954 | 77 | `measured` |
| `no_answer_returned_share` | 1.000 | 1.000 | 1.000 | 31 | `measured` |

| Count | Value |
| --- | --- |
| `queries` | 108 |
| `answerable` | 77 |
| `no_answer` | 31 |
| `no_answer_returned` | 31 |
| `empty_lists` | 0 |

## System `fused-rerank`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.974 | 0.935 | 1.000 | 77 | `measured` |
| `mrr@10` | 0.909 | 0.852 | 0.960 | 77 | `measured` |
| `ndcg@10` | 0.906 | 0.855 | 0.951 | 77 | `measured` |
| `no_answer_returned_share` | 1.000 | 1.000 | 1.000 | 31 | `measured` |

| Count | Value |
| --- | --- |
| `queries` | 108 |
| `answerable` | 77 |
| `no_answer` | 31 |
| `no_answer_returned` | 31 |
| `empty_lists` | 0 |

## System `vector-first`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.948 | 0.896 | 0.987 | 77 | `measured` |
| `mrr@10` | 0.865 | 0.794 | 0.925 | 77 | `measured` |
| `ndcg@10` | 0.872 | 0.808 | 0.927 | 77 | `measured` |
| `no_answer_returned_share` | 1.000 | 1.000 | 1.000 | 31 | `measured` |

| Count | Value |
| --- | --- |
| `queries` | 108 |
| `answerable` | 77 |
| `no_answer` | 31 |
| `no_answer_returned` | 31 |
| `empty_lists` | 0 |

## System `fused-first`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.974 | 0.935 | 1.000 | 77 | `measured` |
| `mrr@10` | 0.902 | 0.833 | 0.954 | 77 | `measured` |
| `ndcg@10` | 0.906 | 0.850 | 0.952 | 77 | `measured` |
| `no_answer_returned_share` | 1.000 | 1.000 | 1.000 | 31 | `measured` |

| Count | Value |
| --- | --- |
| `queries` | 108 |
| `answerable` | 77 |
| `no_answer` | 31 |
| `no_answer_returned` | 31 |
| `empty_lists` | 0 |

## Difference: `keyword` minus `vector`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | -0.052 | -0.117 | 0.013 | 77 | `measured` | did not establish a difference |
| `mrr@10` | -0.051 | -0.130 | 0.025 | 77 | `measured` | did not establish a difference |
| `ndcg@10` | -0.055 | -0.131 | 0.015 | 77 | `measured` | did not establish a difference |
| `no_answer_returned_share` | -0.032 | -0.097 | 0.000 | 31 | `measured` | did not establish a difference |

## Difference: `fused` minus `vector`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.013 | -0.026 | 0.065 | 77 | `measured` | did not establish a difference |
| `mrr@10` | 0.024 | -0.034 | 0.081 | 77 | `measured` | did not establish a difference |
| `ndcg@10` | 0.026 | -0.023 | 0.077 | 77 | `measured` | did not establish a difference |
| `no_answer_returned_share` | 0.000 | 0.000 | 0.000 | 31 | `measured` | did not establish a difference |

## Difference: `fused-rerank` minus `vector`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.013 | -0.026 | 0.052 | 77 | `measured` | did not establish a difference |
| `mrr@10` | 0.026 | -0.039 | 0.087 | 77 | `measured` | did not establish a difference |
| `ndcg@10` | 0.019 | -0.036 | 0.071 | 77 | `measured` | did not establish a difference |
| `no_answer_returned_share` | 0.000 | 0.000 | 0.000 | 31 | `measured` | did not establish a difference |

## Difference: `vector` minus `vector-first`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.013 | -0.026 | 0.052 | 77 | `measured` | did not establish a difference |
| `mrr@10` | 0.018 | -0.009 | 0.053 | 77 | `measured` | did not establish a difference |
| `ndcg@10` | 0.015 | -0.013 | 0.052 | 77 | `measured` | did not establish a difference |
| `no_answer_returned_share` | 0.000 | 0.000 | 0.000 | 31 | `measured` | did not establish a difference |

## Difference: `fused` minus `fused-first`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.000 | -0.039 | 0.039 | 77 | `measured` | did not establish a difference |
| `mrr@10` | 0.006 | -0.024 | 0.039 | 77 | `measured` | did not establish a difference |
| `ndcg@10` | 0.008 | -0.017 | 0.036 | 77 | `measured` | did not establish a difference |
| `no_answer_returned_share` | 0.000 | 0.000 | 0.000 | 31 | `measured` | did not establish a difference |

# Results: `Claims ranking alone`

Every figure on this page is read from the results file. Figures are rounded to three decimal places, half to even; the results file holds them unrounded. Counts, the seed and hashes are shown as stored. The status column says how a figure was obtained. A character that could break a table is written as an escape.

## Run

| Field | Value |
| --- | --- |
| Package | `scorefiles` `0.1.0` |
| Task | `retrieval` |
| Design file | `claims.json` |
| Design file `sha256` | `9c639482c5a5ba80954dcdb4b6e6e4440940339dd954294da8749926bad8caa3` |
| Items | 188 |
| Systems | 6 |
| Interval method | `percentile` bootstrap over items |
| Interval level | 0.950 |
| Repeats | 1000 |
| Seed | 402 |
| Bit generator | `PCG64` |
| `k` | 10 |
| `relevance` | `binary` |

## Input files

| Role | System | Path | Records | `sha256` |
| --- | --- | --- | --- | --- |
| `reference` |  | `reference.jsonl` | 188 | `1fc1c8f2b80be2e8497009895c836dbda327014c11d84650ba1d954964127a3a` |
| `predictions` | `keyword` | `keyword.jsonl` | 188 | `7eceedd07d0198b3e9c3e297edf03fdf273f7277eb6ee7e856901b79515d86e5` |
| `predictions` | `vector` | `vector.jsonl` | 188 | `4a897d397bd8512e50be994c96638e329d5d097400fea818b7868e0647ee754d` |
| `predictions` | `fused` | `fused.jsonl` | 188 | `56240edf8cdf24bca7e50b4c0e72496cdbcc735ef04aad4e778438584d1b000c` |
| `predictions` | `fused-rerank` | `fused-rerank.jsonl` | 188 | `4f0ba8e8b3b7e0b577a55f15146dcfaf37c3297dd6eb5fa4736b11da0372ad0a` |
| `predictions` | `vector-first` | `vector-first.jsonl` | 188 | `547b94f5e90e2c6c3e37298b56e41c283db786be05a8832b4b3d441293210144` |
| `predictions` | `fused-first` | `fused-first.jsonl` | 188 | `6ad13e199c48d3bd688eddf5d5e44e8688a9b86c78d3d8cdcfdd2c9dbd6e3e03` |

## System `keyword`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.936 | 0.904 | 0.968 | 188 | `measured` |
| `mrr@10` | 0.787 | 0.735 | 0.835 | 188 | `measured` |
| `ndcg@10` | 0.819 | 0.774 | 0.859 | 188 | `measured` |

| Count | Value |
| --- | --- |
| `queries` | 188 |
| `answerable` | 188 |
| `no_answer` | 0 |
| `no_answer_returned` | 0 |
| `empty_lists` | 0 |

## System `vector`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.957 | 0.926 | 0.984 | 188 | `measured` |
| `mrr@10` | 0.802 | 0.753 | 0.847 | 188 | `measured` |
| `ndcg@10` | 0.837 | 0.794 | 0.875 | 188 | `measured` |

| Count | Value |
| --- | --- |
| `queries` | 188 |
| `answerable` | 188 |
| `no_answer` | 0 |
| `no_answer_returned` | 0 |
| `empty_lists` | 0 |

## System `fused`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.957 | 0.926 | 0.984 | 188 | `measured` |
| `mrr@10` | 0.830 | 0.785 | 0.873 | 188 | `measured` |
| `ndcg@10` | 0.858 | 0.818 | 0.895 | 188 | `measured` |

| Count | Value |
| --- | --- |
| `queries` | 188 |
| `answerable` | 188 |
| `no_answer` | 0 |
| `no_answer_returned` | 0 |
| `empty_lists` | 0 |

## System `fused-rerank`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.947 | 0.910 | 0.973 | 188 | `measured` |
| `mrr@10` | 0.819 | 0.769 | 0.864 | 188 | `measured` |
| `ndcg@10` | 0.841 | 0.800 | 0.881 | 188 | `measured` |

| Count | Value |
| --- | --- |
| `queries` | 188 |
| `answerable` | 188 |
| `no_answer` | 0 |
| `no_answer_returned` | 0 |
| `empty_lists` | 0 |

## System `vector-first`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.867 | 0.814 | 0.915 | 188 | `measured` |
| `mrr@10` | 0.683 | 0.624 | 0.742 | 188 | `measured` |
| `ndcg@10` | 0.720 | 0.667 | 0.769 | 188 | `measured` |

| Count | Value |
| --- | --- |
| `queries` | 188 |
| `answerable` | 188 |
| `no_answer` | 0 |
| `no_answer_returned` | 0 |
| `empty_lists` | 0 |

## System `fused-first`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.952 | 0.920 | 0.979 | 188 | `measured` |
| `mrr@10` | 0.762 | 0.712 | 0.811 | 188 | `measured` |
| `ndcg@10` | 0.803 | 0.761 | 0.845 | 188 | `measured` |

| Count | Value |
| --- | --- |
| `queries` | 188 |
| `answerable` | 188 |
| `no_answer` | 0 |
| `no_answer_returned` | 0 |
| `empty_lists` | 0 |

## Difference: `keyword` minus `vector`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | -0.021 | -0.053 | 0.011 | 188 | `measured` | did not establish a difference |
| `mrr@10` | -0.015 | -0.060 | 0.030 | 188 | `measured` | did not establish a difference |
| `ndcg@10` | -0.018 | -0.054 | 0.017 | 188 | `measured` | did not establish a difference |

## Difference: `fused` minus `vector`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.000 | -0.021 | 0.027 | 188 | `measured` | did not establish a difference |
| `mrr@10` | 0.029 | -0.005 | 0.063 | 188 | `measured` | did not establish a difference |
| `ndcg@10` | 0.021 | -0.004 | 0.048 | 188 | `measured` | did not establish a difference |

## Difference: `fused-rerank` minus `vector`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | -0.011 | -0.053 | 0.027 | 188 | `measured` | did not establish a difference |
| `mrr@10` | 0.017 | -0.033 | 0.065 | 188 | `measured` | did not establish a difference |
| `ndcg@10` | 0.005 | -0.039 | 0.044 | 188 | `measured` | did not establish a difference |

## Difference: `vector` minus `vector-first`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.090 | 0.043 | 0.138 | 188 | `measured` | the interval excludes zero |
| `mrr@10` | 0.119 | 0.067 | 0.171 | 188 | `measured` | the interval excludes zero |
| `ndcg@10` | 0.116 | 0.071 | 0.164 | 188 | `measured` | the interval excludes zero |

## Difference: `fused` minus `fused-first`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.005 | -0.011 | 0.027 | 188 | `measured` | did not establish a difference |
| `mrr@10` | 0.069 | 0.031 | 0.110 | 188 | `measured` | the interval excludes zero |
| `ndcg@10` | 0.055 | 0.025 | 0.087 | 188 | `measured` | the interval excludes zero |
