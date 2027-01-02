# Ask retrieval

Measured on development data.
Fused uses the deciding score of vector, so both refuse the same questions.

## Questions with refusal

| System | Hit rate at 10 >= 0.72 | Returned share <= 1/3 | Bar met |
| --- | --- | --- | --- |
| keyword | 0.921053 | 1.000000 | no |
| vector | 0.723684 | 0.333333 | yes |
| fused | 0.763158 | 0.333333 | yes |
| fused-rerank | 0.644737 | 0.333333 | no |
| vector-first | 0.763158 | 0.333333 | yes |
| fused-first | 0.789474 | 0.333333 | yes |

## Slowest search

Milliseconds for one question, the largest of the three runs.

| System | questions | claims |
| --- | --- | --- |
| keyword | 90 | 740 |
| vector | 45 | 259 |
| fused | 119 | 1006 |
| fused-rerank | 421 | 3031 |
| vector-first | 23 | 89 |
| fused-first | 104 | 820 |

## Confidence bands

Questions each system returned something for, in thirds by its deciding score. Right means that a returned comment is a relevant one. Bands hold when a higher one was right at least as often, and high more often than low.

| System | Medium from | High from | Low right | Medium right | High right | Holds |
| --- | --- | --- | --- | --- | --- | --- |
| vector | 0.6124526176700716 | 0.6645182561498111 | 15 of 24 | 20 of 24 | 20 of 23 | yes |
| fused | none | none | 15 of 24 | 22 of 24 | 21 of 23 | no |
| fused-rerank | 0.41002848744392395 | 4.370730876922607 | 15 of 21 | 16 of 21 | 18 of 20 | yes |
| vector-first | none | none | 16 of 25 | 22 of 25 | 20 of 24 | no |
| fused-first | none | none | 17 of 25 | 22 of 25 | 21 of 24 | no |

# Results: `Questions with refusal`

Every figure on this page is read from the results file. Figures are rounded to three decimal places, half to even; the results file holds them unrounded. Counts, the seed and hashes are shown as stored. The status column says how a figure was obtained. A character that could break a table is written as an escape.

## Run

| Field | Value |
| --- | --- |
| Package | `scorefiles` `0.1.0` |
| Task | `retrieval` |
| Design file | `questions.json` |
| Design file `sha256` | `90319e4e2307142639f044912af14f5388a4040b9af5a18b28b10af64d8c6eba` |
| Items | 106 |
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
| `reference` |  | `reference.jsonl` | 106 | `7e02b6aa1f75d59869e096b4cdec261ab8067573fb5627a723e4748c67c6b572` |
| `predictions` | `keyword` | `keyword.jsonl` | 106 | `93a4acc2185a5ef11ddb8e7ad88bdf0799a061a3856a9750c2d6914f35702fad` |
| `predictions` | `vector` | `vector.jsonl` | 106 | `ea8a5a95c0b2d888af2aa1cdaa0b3062fd9969bb91c72719c6170ba6c3ead06e` |
| `predictions` | `fused` | `fused.jsonl` | 106 | `5acaba03616826b6ad9703e9024014ea0a720d9b63660e766d4193ea25961d01` |
| `predictions` | `fused-rerank` | `fused-rerank.jsonl` | 106 | `dc961e9c14a66c7ecf26cde98da72c3c1a00ebb62bf2906e7a7777d2734e54eb` |
| `predictions` | `vector-first` | `vector-first.jsonl` | 106 | `5a7f364452dc15c258b2e7fbe696cb605b798c1ab665ab68a426f816ef32c5a6` |
| `predictions` | `fused-first` | `fused-first.jsonl` | 106 | `776e9049e03593e465ef381d7b2de565d7371997e07693a5d0c0d3c09fe8d378` |

## System `keyword`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.921 | 0.868 | 0.974 | 76 | `measured` |
| `mrr@10` | 0.844 | 0.769 | 0.913 | 76 | `measured` |
| `ndcg@10` | 0.839 | 0.768 | 0.902 | 76 | `measured` |
| `no_answer_returned_share` | 1.000 | 1.000 | 1.000 | 30 | `measured` |

| Count | Value |
| --- | --- |
| `queries` | 106 |
| `answerable` | 76 |
| `no_answer` | 30 |
| `no_answer_returned` | 30 |
| `empty_lists` | 0 |

## System `vector`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.724 | 0.631 | 0.816 | 76 | `measured` |
| `mrr@10` | 0.671 | 0.573 | 0.770 | 76 | `measured` |
| `ndcg@10` | 0.678 | 0.581 | 0.771 | 76 | `measured` |
| `no_answer_returned_share` | 0.333 | 0.167 | 0.500 | 30 | `measured` |

| Count | Value |
| --- | --- |
| `queries` | 106 |
| `answerable` | 76 |
| `no_answer` | 30 |
| `no_answer_returned` | 10 |
| `empty_lists` | 35 |

## System `fused`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.763 | 0.671 | 0.855 | 76 | `measured` |
| `mrr@10` | 0.698 | 0.605 | 0.791 | 76 | `measured` |
| `ndcg@10` | 0.702 | 0.612 | 0.790 | 76 | `measured` |
| `no_answer_returned_share` | 0.333 | 0.167 | 0.500 | 30 | `measured` |

| Count | Value |
| --- | --- |
| `queries` | 106 |
| `answerable` | 76 |
| `no_answer` | 30 |
| `no_answer_returned` | 10 |
| `empty_lists` | 35 |

## System `fused-rerank`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.645 | 0.539 | 0.737 | 76 | `measured` |
| `mrr@10` | 0.617 | 0.511 | 0.714 | 76 | `measured` |
| `ndcg@10` | 0.605 | 0.503 | 0.700 | 76 | `measured` |
| `no_answer_returned_share` | 0.333 | 0.167 | 0.500 | 30 | `measured` |

| Count | Value |
| --- | --- |
| `queries` | 106 |
| `answerable` | 76 |
| `no_answer` | 30 |
| `no_answer_returned` | 10 |
| `empty_lists` | 44 |

## System `vector-first`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.763 | 0.658 | 0.855 | 76 | `measured` |
| `mrr@10` | 0.721 | 0.622 | 0.810 | 76 | `measured` |
| `ndcg@10` | 0.725 | 0.626 | 0.812 | 76 | `measured` |
| `no_answer_returned_share` | 0.333 | 0.167 | 0.500 | 30 | `measured` |

| Count | Value |
| --- | --- |
| `queries` | 106 |
| `answerable` | 76 |
| `no_answer` | 30 |
| `no_answer_returned` | 10 |
| `empty_lists` | 32 |

## System `fused-first`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.789 | 0.697 | 0.868 | 76 | `measured` |
| `mrr@10` | 0.747 | 0.652 | 0.833 | 76 | `measured` |
| `ndcg@10` | 0.745 | 0.655 | 0.828 | 76 | `measured` |
| `no_answer_returned_share` | 0.333 | 0.167 | 0.500 | 30 | `measured` |

| Count | Value |
| --- | --- |
| `queries` | 106 |
| `answerable` | 76 |
| `no_answer` | 30 |
| `no_answer_returned` | 10 |
| `empty_lists` | 32 |

## Difference: `keyword` minus `vector`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.197 | 0.092 | 0.303 | 76 | `measured` | the interval excludes zero |
| `mrr@10` | 0.174 | 0.075 | 0.274 | 76 | `measured` | the interval excludes zero |
| `ndcg@10` | 0.161 | 0.061 | 0.263 | 76 | `measured` | the interval excludes zero |
| `no_answer_returned_share` | 0.667 | 0.500 | 0.833 | 30 | `measured` | the interval excludes zero |

## Difference: `fused` minus `vector`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.039 | -0.013 | 0.105 | 76 | `measured` | did not establish a difference |
| `mrr@10` | 0.027 | -0.008 | 0.063 | 76 | `measured` | did not establish a difference |
| `ndcg@10` | 0.024 | -0.012 | 0.062 | 76 | `measured` | did not establish a difference |
| `no_answer_returned_share` | 0.000 | 0.000 | 0.000 | 30 | `measured` | did not establish a difference |

## Difference: `fused-rerank` minus `vector`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | -0.079 | -0.211 | 0.053 | 76 | `measured` | did not establish a difference |
| `mrr@10` | -0.054 | -0.180 | 0.069 | 76 | `measured` | did not establish a difference |
| `ndcg@10` | -0.073 | -0.198 | 0.047 | 76 | `measured` | did not establish a difference |
| `no_answer_returned_share` | 0.000 | -0.134 | 0.167 | 30 | `measured` | did not establish a difference |

## Difference: `vector` minus `vector-first`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | -0.039 | -0.118 | 0.039 | 76 | `measured` | did not establish a difference |
| `mrr@10` | -0.050 | -0.121 | 0.022 | 76 | `measured` | did not establish a difference |
| `ndcg@10` | -0.047 | -0.119 | 0.024 | 76 | `measured` | did not establish a difference |
| `no_answer_returned_share` | 0.000 | -0.167 | 0.133 | 30 | `measured` | did not establish a difference |

## Difference: `fused` minus `fused-first`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | -0.026 | -0.105 | 0.066 | 76 | `measured` | did not establish a difference |
| `mrr@10` | -0.049 | -0.119 | 0.016 | 76 | `measured` | did not establish a difference |
| `ndcg@10` | -0.044 | -0.115 | 0.025 | 76 | `measured` | did not establish a difference |
| `no_answer_returned_share` | 0.000 | -0.167 | 0.133 | 30 | `measured` | did not establish a difference |

# Results: `Questions ranking alone`

Every figure on this page is read from the results file. Figures are rounded to three decimal places, half to even; the results file holds them unrounded. Counts, the seed and hashes are shown as stored. The status column says how a figure was obtained. A character that could break a table is written as an escape.

## Run

| Field | Value |
| --- | --- |
| Package | `scorefiles` `0.1.0` |
| Task | `retrieval` |
| Design file | `ranking.json` |
| Design file `sha256` | `a791198c0a80419f10b96547db29120359dd2f258320eeaa7ac74bbb90a116ed` |
| Items | 106 |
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
| `reference` |  | `reference.jsonl` | 106 | `7e02b6aa1f75d59869e096b4cdec261ab8067573fb5627a723e4748c67c6b572` |
| `predictions` | `keyword` | `keyword.jsonl` | 106 | `93a4acc2185a5ef11ddb8e7ad88bdf0799a061a3856a9750c2d6914f35702fad` |
| `predictions` | `vector` | `vector.jsonl` | 106 | `03bab9c418a36bf1c8a2f1473ceef20d85933cabfb6d4f349cf40bc2838b1242` |
| `predictions` | `fused` | `fused.jsonl` | 106 | `805419c644ae0aeec002f2e1519f63c7228f93f179cd49edc11d52c9525f624a` |
| `predictions` | `fused-rerank` | `fused-rerank.jsonl` | 106 | `aefc91e01c97842059fe99b1e2449de2eb047ff6127f3f4557c3fa7ed5291c14` |
| `predictions` | `vector-first` | `vector-first.jsonl` | 106 | `0c7af574c1bb96a6afd6916680e5f25310fdb174cc3a040dbd175628c744eff1` |
| `predictions` | `fused-first` | `fused-first.jsonl` | 106 | `6b3fe92b6652afe794747075f94863afb6da8950e92e6bd76115dae646d65aef` |

## System `keyword`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.921 | 0.868 | 0.974 | 76 | `measured` |
| `mrr@10` | 0.844 | 0.769 | 0.913 | 76 | `measured` |
| `ndcg@10` | 0.839 | 0.768 | 0.902 | 76 | `measured` |
| `no_answer_returned_share` | 1.000 | 1.000 | 1.000 | 30 | `measured` |

| Count | Value |
| --- | --- |
| `queries` | 106 |
| `answerable` | 76 |
| `no_answer` | 30 |
| `no_answer_returned` | 30 |
| `empty_lists` | 0 |

## System `vector`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.921 | 0.855 | 0.974 | 76 | `measured` |
| `mrr@10` | 0.820 | 0.742 | 0.889 | 76 | `measured` |
| `ndcg@10` | 0.840 | 0.770 | 0.900 | 76 | `measured` |
| `no_answer_returned_share` | 1.000 | 1.000 | 1.000 | 30 | `measured` |

| Count | Value |
| --- | --- |
| `queries` | 106 |
| `answerable` | 76 |
| `no_answer` | 30 |
| `no_answer_returned` | 30 |
| `empty_lists` | 0 |

## System `fused`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.961 | 0.908 | 1.000 | 76 | `measured` |
| `mrr@10` | 0.885 | 0.821 | 0.946 | 76 | `measured` |
| `ndcg@10` | 0.892 | 0.833 | 0.943 | 76 | `measured` |
| `no_answer_returned_share` | 1.000 | 1.000 | 1.000 | 30 | `measured` |

| Count | Value |
| --- | --- |
| `queries` | 106 |
| `answerable` | 76 |
| `no_answer` | 30 |
| `no_answer_returned` | 30 |
| `empty_lists` | 0 |

## System `fused-rerank`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.961 | 0.908 | 1.000 | 76 | `measured` |
| `mrr@10` | 0.858 | 0.789 | 0.920 | 76 | `measured` |
| `ndcg@10` | 0.863 | 0.805 | 0.916 | 76 | `measured` |
| `no_answer_returned_share` | 1.000 | 1.000 | 1.000 | 30 | `measured` |

| Count | Value |
| --- | --- |
| `queries` | 106 |
| `answerable` | 76 |
| `no_answer` | 30 |
| `no_answer_returned` | 30 |
| `empty_lists` | 0 |

## System `vector-first`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.895 | 0.829 | 0.961 | 76 | `measured` |
| `mrr@10` | 0.793 | 0.713 | 0.866 | 76 | `measured` |
| `ndcg@10` | 0.813 | 0.738 | 0.883 | 76 | `measured` |
| `no_answer_returned_share` | 1.000 | 1.000 | 1.000 | 30 | `measured` |

| Count | Value |
| --- | --- |
| `queries` | 106 |
| `answerable` | 76 |
| `no_answer` | 30 |
| `no_answer_returned` | 30 |
| `empty_lists` | 0 |

## System `fused-first`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.947 | 0.895 | 0.987 | 76 | `measured` |
| `mrr@10` | 0.886 | 0.819 | 0.950 | 76 | `measured` |
| `ndcg@10` | 0.889 | 0.829 | 0.945 | 76 | `measured` |
| `no_answer_returned_share` | 1.000 | 1.000 | 1.000 | 30 | `measured` |

| Count | Value |
| --- | --- |
| `queries` | 106 |
| `answerable` | 76 |
| `no_answer` | 30 |
| `no_answer_returned` | 30 |
| `empty_lists` | 0 |

## Difference: `keyword` minus `vector`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.000 | -0.066 | 0.053 | 76 | `measured` | did not establish a difference |
| `mrr@10` | 0.024 | -0.048 | 0.099 | 76 | `measured` | did not establish a difference |
| `ndcg@10` | -0.001 | -0.069 | 0.060 | 76 | `measured` | did not establish a difference |
| `no_answer_returned_share` | 0.000 | 0.000 | 0.000 | 30 | `measured` | did not establish a difference |

## Difference: `fused` minus `vector`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.039 | -0.013 | 0.105 | 76 | `measured` | did not establish a difference |
| `mrr@10` | 0.065 | 0.017 | 0.117 | 76 | `measured` | the interval excludes zero |
| `ndcg@10` | 0.052 | 0.008 | 0.096 | 76 | `measured` | the interval excludes zero |
| `no_answer_returned_share` | 0.000 | 0.000 | 0.000 | 30 | `measured` | did not establish a difference |

## Difference: `fused-rerank` minus `vector`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.039 | -0.013 | 0.105 | 76 | `measured` | did not establish a difference |
| `mrr@10` | 0.038 | -0.029 | 0.105 | 76 | `measured` | did not establish a difference |
| `ndcg@10` | 0.023 | -0.032 | 0.079 | 76 | `measured` | did not establish a difference |
| `no_answer_returned_share` | 0.000 | 0.000 | 0.000 | 30 | `measured` | did not establish a difference |

## Difference: `vector` minus `vector-first`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.026 | -0.026 | 0.079 | 76 | `measured` | did not establish a difference |
| `mrr@10` | 0.027 | -0.011 | 0.074 | 76 | `measured` | did not establish a difference |
| `ndcg@10` | 0.027 | -0.011 | 0.073 | 76 | `measured` | did not establish a difference |
| `no_answer_returned_share` | 0.000 | 0.000 | 0.000 | 30 | `measured` | did not establish a difference |

## Difference: `fused` minus `fused-first`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.013 | -0.026 | 0.066 | 76 | `measured` | did not establish a difference |
| `mrr@10` | -0.001 | -0.019 | 0.013 | 76 | `measured` | did not establish a difference |
| `ndcg@10` | 0.002 | -0.017 | 0.021 | 76 | `measured` | did not establish a difference |
| `no_answer_returned_share` | 0.000 | 0.000 | 0.000 | 30 | `measured` | did not establish a difference |

# Results: `Claims ranking alone`

Every figure on this page is read from the results file. Figures are rounded to three decimal places, half to even; the results file holds them unrounded. Counts, the seed and hashes are shown as stored. The status column says how a figure was obtained. A character that could break a table is written as an escape.

## Run

| Field | Value |
| --- | --- |
| Package | `scorefiles` `0.1.0` |
| Task | `retrieval` |
| Design file | `claims.json` |
| Design file `sha256` | `9c639482c5a5ba80954dcdb4b6e6e4440940339dd954294da8749926bad8caa3` |
| Items | 505 |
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
| `reference` |  | `reference.jsonl` | 505 | `7bd8c0077bb2a3c019cfa65a7da5afd081d409dcd7b37848ed8954d81d30e9a5` |
| `predictions` | `keyword` | `keyword.jsonl` | 505 | `5ff3ebf18b407dc2fadbc8adf1d6bb1fd1f4e88c618d95ca09996f6ad14a3068` |
| `predictions` | `vector` | `vector.jsonl` | 505 | `2066c69bc99601dd5bbbcfac98d05eceb310340407e5eef8d8dbb94415cdd798` |
| `predictions` | `fused` | `fused.jsonl` | 505 | `5abf18ed0656dfe8093ebaa4857a8d92f295d5ae9bf1ca7ad6df56f3333c1e1f` |
| `predictions` | `fused-rerank` | `fused-rerank.jsonl` | 505 | `10de113330b9919f7f296d78f6d383ea90c7dfc6304b7ec2049c0a5e08bc5e03` |
| `predictions` | `vector-first` | `vector-first.jsonl` | 505 | `4df6549d6aeb80d9095adf093db007c8d32946448eb968ec237661bbe681e0bb` |
| `predictions` | `fused-first` | `fused-first.jsonl` | 505 | `1fa10d5b50f22713f2c0470630c5af2c1fcd46bceb80669d0aa5fe493d12b687` |

## System `keyword`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.943 | 0.921 | 0.962 | 505 | `measured` |
| `mrr@10` | 0.823 | 0.790 | 0.850 | 505 | `measured` |
| `ndcg@10` | 0.847 | 0.817 | 0.872 | 505 | `measured` |

| Count | Value |
| --- | --- |
| `queries` | 505 |
| `answerable` | 505 |
| `no_answer` | 0 |
| `no_answer_returned` | 0 |
| `empty_lists` | 0 |

## System `vector`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.954 | 0.935 | 0.972 | 505 | `measured` |
| `mrr@10` | 0.831 | 0.803 | 0.857 | 505 | `measured` |
| `ndcg@10` | 0.856 | 0.832 | 0.879 | 505 | `measured` |

| Count | Value |
| --- | --- |
| `queries` | 505 |
| `answerable` | 505 |
| `no_answer` | 0 |
| `no_answer_returned` | 0 |
| `empty_lists` | 0 |

## System `fused`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.972 | 0.956 | 0.986 | 505 | `measured` |
| `mrr@10` | 0.850 | 0.822 | 0.875 | 505 | `measured` |
| `ndcg@10` | 0.874 | 0.849 | 0.896 | 505 | `measured` |

| Count | Value |
| --- | --- |
| `queries` | 505 |
| `answerable` | 505 |
| `no_answer` | 0 |
| `no_answer_returned` | 0 |
| `empty_lists` | 0 |

## System `fused-rerank`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.956 | 0.937 | 0.974 | 505 | `measured` |
| `mrr@10` | 0.826 | 0.796 | 0.853 | 505 | `measured` |
| `ndcg@10` | 0.854 | 0.829 | 0.877 | 505 | `measured` |

| Count | Value |
| --- | --- |
| `queries` | 505 |
| `answerable` | 505 |
| `no_answer` | 0 |
| `no_answer_returned` | 0 |
| `empty_lists` | 0 |

## System `vector-first`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.885 | 0.855 | 0.911 | 505 | `measured` |
| `mrr@10` | 0.725 | 0.692 | 0.757 | 505 | `measured` |
| `ndcg@10` | 0.755 | 0.726 | 0.784 | 505 | `measured` |

| Count | Value |
| --- | --- |
| `queries` | 505 |
| `answerable` | 505 |
| `no_answer` | 0 |
| `no_answer_returned` | 0 |
| `empty_lists` | 0 |

## System `fused-first`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.947 | 0.927 | 0.966 | 505 | `measured` |
| `mrr@10` | 0.798 | 0.769 | 0.827 | 505 | `measured` |
| `ndcg@10` | 0.827 | 0.802 | 0.852 | 505 | `measured` |

| Count | Value |
| --- | --- |
| `queries` | 505 |
| `answerable` | 505 |
| `no_answer` | 0 |
| `no_answer_returned` | 0 |
| `empty_lists` | 0 |

## Difference: `keyword` minus `vector`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | -0.012 | -0.036 | 0.014 | 505 | `measured` | did not establish a difference |
| `mrr@10` | -0.008 | -0.038 | 0.018 | 505 | `measured` | did not establish a difference |
| `ndcg@10` | -0.009 | -0.034 | 0.016 | 505 | `measured` | did not establish a difference |

## Difference: `fused` minus `vector`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.018 | 0.002 | 0.034 | 505 | `measured` | the interval excludes zero |
| `mrr@10` | 0.019 | -0.002 | 0.041 | 505 | `measured` | did not establish a difference |
| `ndcg@10` | 0.018 | 0.001 | 0.037 | 505 | `measured` | the interval excludes zero |

## Difference: `fused-rerank` minus `vector`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.002 | -0.020 | 0.022 | 505 | `measured` | did not establish a difference |
| `mrr@10` | -0.005 | -0.034 | 0.024 | 505 | `measured` | did not establish a difference |
| `ndcg@10` | -0.002 | -0.024 | 0.022 | 505 | `measured` | did not establish a difference |

## Difference: `vector` minus `vector-first`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.069 | 0.046 | 0.095 | 505 | `measured` | the interval excludes zero |
| `mrr@10` | 0.106 | 0.080 | 0.135 | 505 | `measured` | the interval excludes zero |
| `ndcg@10` | 0.101 | 0.077 | 0.127 | 505 | `measured` | the interval excludes zero |

## Difference: `fused` minus `fused-first`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `hit_rate@10` | 0.026 | 0.014 | 0.040 | 505 | `measured` | the interval excludes zero |
| `mrr@10` | 0.052 | 0.031 | 0.072 | 505 | `measured` | the interval excludes zero |
| `ndcg@10` | 0.047 | 0.029 | 0.064 | 505 | `measured` | the interval excludes zero |
