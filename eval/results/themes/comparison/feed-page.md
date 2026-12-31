# Results: `themes feed`

Every figure on this page is read from the results file. Figures are rounded to three decimal places, half to even; the results file holds them unrounded. Counts, the seed and hashes are shown as stored. The status column says how a figure was obtained. A character that could break a table is written as an escape.

## Run

| Field | Value |
| --- | --- |
| Package | `scorefiles` `0.1.0` |
| Task | `grouping` |
| Design file | `design.json` |
| Design file `sha256` | `f75edac2e2e99375f1c564089a33b9dbf35e437e994222cdacd7f879911f6f04` |
| Items | 4990 |
| Systems | 14 |
| Interval method | `percentile` bootstrap over items |
| Interval level | 0.950 |
| Repeats | 1000 |
| Seed | 402 |
| Bit generator | `PCG64` |
| `unassigned` | `one_group` |

## Input files

| Role | System | Path | Records | `sha256` |
| --- | --- | --- | --- | --- |
| `reference` |  | `reference.jsonl` | 4990 | `c6e5449d376e75bd45dbda6ba4fd7fee7c700874c2be1f5d25be68beab99b4af` |
| `predictions` | `layer-own` | `feed-layer-own.jsonl` | 4990 | `1517b8f546f63c33ec6f666a7ce48edb6751be68a8373f45661d87e863a60b9c` |
| `predictions` | `layer-standard` | `feed-layer-standard.jsonl` | 4990 | `3b6fefd266160ab5a7b00785a026aff7772a4f64782f82f1aa49050ce8376c2b` |
| `predictions` | `layer-plain` | `feed-layer-plain.jsonl` | 4990 | `e8dacdc62521d2599e86f39d18eb3afda09940cc1ae6e5a23f9c7a706ddee994` |
| `predictions` | `app-own` | `feed-app-own.jsonl` | 4990 | `78556ddb76f2c45295d62e67d637e0c9a019b588f81576ab5179229faee644b8` |
| `predictions` | `app-standard` | `feed-app-standard.jsonl` | 4990 | `4d5f778a85f4fc3b7e3bded06c7736e8b3505ae646dc3c6aecdd70bdcd8bbe30` |
| `predictions` | `app-plain` | `feed-app-plain.jsonl` | 4990 | `4bb93882746124ed64f0e8062f363903ec3979179d118b8523f0ebfe63944374` |
| `predictions` | `standard` | `feed-standard.jsonl` | 4990 | `532cb2999b350432705baee467e2c83928c429b8b543fd37c4faa75e63458f9b` |
| `predictions` | `kmeans-own` | `feed-kmeans-own.jsonl` | 4990 | `1225b0042b1bc7c9e9258525860b3ef418f8cea009ebdc7ff91dab83432c1b5a` |
| `predictions` | `kmeans-standard` | `feed-kmeans-standard.jsonl` | 4990 | `4c9843d9e39518906e750adbc679cbf2e8ed23c69438c4d18a1769f91ece6a5e` |
| `predictions` | `kmeans-plain` | `feed-kmeans-plain.jsonl` | 4990 | `6bedc5bf008bff8c00bf0727454eb739029e72e9fb3d7ea315de389191148645` |
| `predictions` | `kmeans-app-own` | `feed-kmeans-app-own.jsonl` | 4990 | `38dc42bd23f512136fbd691eb3e63fe970c3df3ca8d9b0bc1c8a0c62d7f2f216` |
| `predictions` | `kmeans-app-standard` | `feed-kmeans-app-standard.jsonl` | 4990 | `10f4c09e181a75cd77e9211ffa7158e510bfcccdefb14d0e61bd59762b77ca9e` |
| `predictions` | `kmeans-app-plain` | `feed-kmeans-app-plain.jsonl` | 4990 | `6d1d59f215bca202900f0f096246d4870d50375a557de63e502f791fc369cc2a` |
| `predictions` | `kmeans-standard-alone` | `feed-kmeans-standard-alone.jsonl` | 4990 | `4c9843d9e39518906e750adbc679cbf2e8ed23c69438c4d18a1769f91ece6a5e` |

## System `layer-own`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `v_measure` | 0.717 | 0.719 | 0.733 | 4990 | `measured` |
| `homogeneity` | 0.715 | 0.714 | 0.731 | 4990 | `measured` |
| `completeness` | 0.719 | 0.722 | 0.735 | 4990 | `measured` |
| `purity` | 0.577 | 0.569 | 0.595 | 4990 | `measured` |
| `unassigned_share` | 0.088 | 0.080 | 0.096 | 4990 | `measured` |

| Count | Value |
| --- | --- |
| `items` | 4990 |
| `unassigned` | 440 |
| `reference_groups` | 77 |
| `predicted_groups` | 147 |

## System `layer-standard`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `v_measure` | 0.693 | 0.694 | 0.708 | 4990 | `measured` |
| `homogeneity` | 0.615 | 0.615 | 0.629 | 4990 | `measured` |
| `completeness` | 0.793 | 0.794 | 0.811 | 4990 | `measured` |
| `purity` | 0.377 | 0.375 | 0.398 | 4990 | `measured` |
| `unassigned_share` | 0.008 | 0.006 | 0.011 | 4990 | `measured` |

| Count | Value |
| --- | --- |
| `items` | 4990 |
| `unassigned` | 42 |
| `reference_groups` | 77 |
| `predicted_groups` | 31 |

## System `layer-plain`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `v_measure` | 0.672 | 0.673 | 0.687 | 4990 | `measured` |
| `homogeneity` | 0.639 | 0.637 | 0.655 | 4990 | `measured` |
| `completeness` | 0.707 | 0.710 | 0.724 | 4990 | `measured` |
| `purity` | 0.469 | 0.460 | 0.487 | 4990 | `measured` |
| `unassigned_share` | 0.098 | 0.089 | 0.107 | 4990 | `measured` |

| Count | Value |
| --- | --- |
| `items` | 4990 |
| `unassigned` | 490 |
| `reference_groups` | 77 |
| `predicted_groups` | 136 |

## System `app-own`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `v_measure` | 0.699 | 0.699 | 0.714 | 4990 | `measured` |
| `homogeneity` | 0.680 | 0.678 | 0.696 | 4990 | `measured` |
| `completeness` | 0.718 | 0.721 | 0.734 | 4990 | `measured` |
| `purity` | 0.549 | 0.541 | 0.566 | 4990 | `measured` |
| `unassigned_share` | 0.119 | 0.110 | 0.128 | 4990 | `measured` |

| Count | Value |
| --- | --- |
| `items` | 4990 |
| `unassigned` | 592 |
| `reference_groups` | 77 |
| `predicted_groups` | 126 |

## System `app-standard`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `v_measure` | 0.524 | 0.525 | 0.545 | 4990 | `measured` |
| `homogeneity` | 0.435 | 0.435 | 0.454 | 4990 | `measured` |
| `completeness` | 0.660 | 0.663 | 0.685 | 4990 | `measured` |
| `purity` | 0.273 | 0.266 | 0.289 | 4990 | `measured` |
| `unassigned_share` | 0.032 | 0.027 | 0.037 | 4990 | `measured` |

| Count | Value |
| --- | --- |
| `items` | 4990 |
| `unassigned` | 161 |
| `reference_groups` | 77 |
| `predicted_groups` | 29 |

## System `app-plain`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `v_measure` | 0.711 | 0.715 | 0.730 | 4990 | `measured` |
| `homogeneity` | 0.695 | 0.696 | 0.713 | 4990 | `measured` |
| `completeness` | 0.729 | 0.734 | 0.748 | 4990 | `measured` |
| `purity` | 0.532 | 0.526 | 0.553 | 4990 | `measured` |
| `unassigned_share` | 0.047 | 0.041 | 0.053 | 4990 | `measured` |

| Count | Value |
| --- | --- |
| `items` | 4990 |
| `unassigned` | 235 |
| `reference_groups` | 77 |
| `predicted_groups` | 128 |

## System `standard`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `v_measure` | 0.629 | 0.628 | 0.645 | 4990 | `measured` |
| `homogeneity` | 0.547 | 0.546 | 0.563 | 4990 | `measured` |
| `completeness` | 0.738 | 0.739 | 0.756 | 4990 | `measured` |
| `purity` | 0.318 | 0.314 | 0.337 | 4990 | `measured` |
| `unassigned_share` | 0.117 | 0.108 | 0.125 | 4990 | `measured` |

| Count | Value |
| --- | --- |
| `items` | 4990 |
| `unassigned` | 582 |
| `reference_groups` | 77 |
| `predicted_groups` | 31 |

## System `kmeans-own`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `v_measure` | 0.787 | 0.791 | 0.803 | 4990 | `measured` |
| `homogeneity` | 0.820 | 0.823 | 0.836 | 4990 | `measured` |
| `completeness` | 0.757 | 0.761 | 0.773 | 4990 | `measured` |
| `purity` | 0.712 | 0.706 | 0.730 | 4990 | `measured` |
| `unassigned_share` | 0.000 | 0.000 | 0.000 | 4990 | `measured` |

| Count | Value |
| --- | --- |
| `items` | 4990 |
| `unassigned` | 0 |
| `reference_groups` | 77 |
| `predicted_groups` | 147 |

## System `kmeans-standard`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `v_measure` | 0.675 | 0.675 | 0.689 | 4990 | `measured` |
| `homogeneity` | 0.582 | 0.581 | 0.595 | 4990 | `measured` |
| `completeness` | 0.803 | 0.803 | 0.819 | 4990 | `measured` |
| `purity` | 0.342 | 0.335 | 0.359 | 4990 | `measured` |
| `unassigned_share` | 0.000 | 0.000 | 0.000 | 4990 | `measured` |

| Count | Value |
| --- | --- |
| `items` | 4990 |
| `unassigned` | 0 |
| `reference_groups` | 77 |
| `predicted_groups` | 31 |

## System `kmeans-plain`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `v_measure` | 0.785 | 0.788 | 0.800 | 4990 | `measured` |
| `homogeneity` | 0.812 | 0.815 | 0.828 | 4990 | `measured` |
| `completeness` | 0.759 | 0.762 | 0.774 | 4990 | `measured` |
| `purity` | 0.700 | 0.693 | 0.718 | 4990 | `measured` |
| `unassigned_share` | 0.000 | 0.000 | 0.000 | 4990 | `measured` |

| Count | Value |
| --- | --- |
| `items` | 4990 |
| `unassigned` | 0 |
| `reference_groups` | 77 |
| `predicted_groups` | 136 |

## System `kmeans-app-own`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `v_measure` | 0.781 | 0.784 | 0.797 | 4990 | `measured` |
| `homogeneity` | 0.799 | 0.802 | 0.815 | 4990 | `measured` |
| `completeness` | 0.763 | 0.766 | 0.779 | 4990 | `measured` |
| `purity` | 0.684 | 0.677 | 0.703 | 4990 | `measured` |
| `unassigned_share` | 0.000 | 0.000 | 0.000 | 4990 | `measured` |

| Count | Value |
| --- | --- |
| `items` | 4990 |
| `unassigned` | 0 |
| `reference_groups` | 77 |
| `predicted_groups` | 126 |

## System `kmeans-app-standard`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `v_measure` | 0.665 | 0.664 | 0.679 | 4990 | `measured` |
| `homogeneity` | 0.568 | 0.567 | 0.581 | 4990 | `measured` |
| `completeness` | 0.802 | 0.802 | 0.817 | 4990 | `measured` |
| `purity` | 0.321 | 0.316 | 0.339 | 4990 | `measured` |
| `unassigned_share` | 0.000 | 0.000 | 0.000 | 4990 | `measured` |

| Count | Value |
| --- | --- |
| `items` | 4990 |
| `unassigned` | 0 |
| `reference_groups` | 77 |
| `predicted_groups` | 29 |

## System `kmeans-app-plain`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `v_measure` | 0.780 | 0.783 | 0.796 | 4990 | `measured` |
| `homogeneity` | 0.801 | 0.804 | 0.817 | 4990 | `measured` |
| `completeness` | 0.761 | 0.764 | 0.777 | 4990 | `measured` |
| `purity` | 0.682 | 0.675 | 0.700 | 4990 | `measured` |
| `unassigned_share` | 0.000 | 0.000 | 0.000 | 4990 | `measured` |

| Count | Value |
| --- | --- |
| `items` | 4990 |
| `unassigned` | 0 |
| `reference_groups` | 77 |
| `predicted_groups` | 128 |

## System `kmeans-standard-alone`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `v_measure` | 0.675 | 0.675 | 0.689 | 4990 | `measured` |
| `homogeneity` | 0.582 | 0.581 | 0.595 | 4990 | `measured` |
| `completeness` | 0.803 | 0.803 | 0.819 | 4990 | `measured` |
| `purity` | 0.342 | 0.335 | 0.359 | 4990 | `measured` |
| `unassigned_share` | 0.000 | 0.000 | 0.000 | 4990 | `measured` |

| Count | Value |
| --- | --- |
| `items` | 4990 |
| `unassigned` | 0 |
| `reference_groups` | 77 |
| `predicted_groups` | 31 |

## Difference: `layer-own` minus `kmeans-own`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `v_measure` | -0.070 | -0.078 | -0.065 | 4990 | `measured` | the interval excludes zero |
| `homogeneity` | -0.106 | -0.115 | -0.099 | 4990 | `measured` | the interval excludes zero |
| `completeness` | -0.037 | -0.043 | -0.033 | 4990 | `measured` | the interval excludes zero |
| `purity` | -0.136 | -0.150 | -0.123 | 4990 | `measured` | the interval excludes zero |
| `unassigned_share` | 0.088 | 0.080 | 0.096 | 4990 | `measured` | the interval excludes zero |

## Difference: `layer-standard` minus `kmeans-standard`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `v_measure` | 0.018 | 0.012 | 0.026 | 4990 | `measured` | the interval excludes zero |
| `homogeneity` | 0.033 | 0.027 | 0.041 | 4990 | `measured` | the interval excludes zero |
| `completeness` | -0.010 | -0.016 | -0.002 | 4990 | `measured` | the interval excludes zero |
| `purity` | 0.034 | 0.025 | 0.052 | 4990 | `measured` | the interval excludes zero |
| `unassigned_share` | 0.008 | 0.006 | 0.011 | 4990 | `measured` | the interval excludes zero |

## Difference: `layer-plain` minus `kmeans-plain`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `v_measure` | -0.113 | -0.121 | -0.107 | 4990 | `measured` | the interval excludes zero |
| `homogeneity` | -0.173 | -0.184 | -0.166 | 4990 | `measured` | the interval excludes zero |
| `completeness` | -0.051 | -0.058 | -0.045 | 4990 | `measured` | the interval excludes zero |
| `purity` | -0.231 | -0.245 | -0.216 | 4990 | `measured` | the interval excludes zero |
| `unassigned_share` | 0.098 | 0.089 | 0.107 | 4990 | `measured` | the interval excludes zero |

## Difference: `app-own` minus `kmeans-app-own`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `v_measure` | -0.082 | -0.090 | -0.077 | 4990 | `measured` | the interval excludes zero |
| `homogeneity` | -0.119 | -0.130 | -0.113 | 4990 | `measured` | the interval excludes zero |
| `completeness` | -0.045 | -0.052 | -0.040 | 4990 | `measured` | the interval excludes zero |
| `purity` | -0.135 | -0.149 | -0.123 | 4990 | `measured` | the interval excludes zero |
| `unassigned_share` | 0.119 | 0.110 | 0.128 | 4990 | `measured` | the interval excludes zero |

## Difference: `app-standard` minus `kmeans-app-standard`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `v_measure` | -0.141 | -0.146 | -0.127 | 4990 | `measured` | the interval excludes zero |
| `homogeneity` | -0.134 | -0.139 | -0.121 | 4990 | `measured` | the interval excludes zero |
| `completeness` | -0.142 | -0.146 | -0.125 | 4990 | `measured` | the interval excludes zero |
| `purity` | -0.048 | -0.062 | -0.039 | 4990 | `measured` | the interval excludes zero |
| `unassigned_share` | 0.032 | 0.027 | 0.037 | 4990 | `measured` | the interval excludes zero |

## Difference: `app-plain` minus `kmeans-app-plain`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `v_measure` | -0.069 | -0.074 | -0.061 | 4990 | `measured` | the interval excludes zero |
| `homogeneity` | -0.106 | -0.113 | -0.098 | 4990 | `measured` | the interval excludes zero |
| `completeness` | -0.031 | -0.036 | -0.023 | 4990 | `measured` | the interval excludes zero |
| `purity` | -0.149 | -0.162 | -0.136 | 4990 | `measured` | the interval excludes zero |
| `unassigned_share` | 0.047 | 0.041 | 0.053 | 4990 | `measured` | the interval excludes zero |

## Difference: `standard` minus `kmeans-standard-alone`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `v_measure` | -0.046 | -0.053 | -0.037 | 4990 | `measured` | the interval excludes zero |
| `homogeneity` | -0.035 | -0.042 | -0.026 | 4990 | `measured` | the interval excludes zero |
| `completeness` | -0.065 | -0.072 | -0.055 | 4990 | `measured` | the interval excludes zero |
| `purity` | -0.025 | -0.036 | -0.010 | 4990 | `measured` | the interval excludes zero |
| `unassigned_share` | 0.117 | 0.108 | 0.125 | 4990 | `measured` | the interval excludes zero |

## Difference: `layer-own` minus `layer-standard`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `v_measure` | 0.024 | 0.016 | 0.033 | 4990 | `measured` | the interval excludes zero |
| `homogeneity` | 0.100 | 0.091 | 0.109 | 4990 | `measured` | the interval excludes zero |
| `completeness` | -0.074 | -0.081 | -0.066 | 4990 | `measured` | the interval excludes zero |
| `purity` | 0.200 | 0.180 | 0.210 | 4990 | `measured` | the interval excludes zero |
| `unassigned_share` | 0.080 | 0.072 | 0.087 | 4990 | `measured` | the interval excludes zero |

## Difference: `app-own` minus `app-standard`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `v_measure` | 0.175 | 0.162 | 0.180 | 4990 | `measured` | the interval excludes zero |
| `homogeneity` | 0.245 | 0.233 | 0.253 | 4990 | `measured` | the interval excludes zero |
| `completeness` | 0.059 | 0.043 | 0.063 | 4990 | `measured` | the interval excludes zero |
| `purity` | 0.276 | 0.263 | 0.289 | 4990 | `measured` | the interval excludes zero |
| `unassigned_share` | 0.086 | 0.076 | 0.097 | 4990 | `measured` | the interval excludes zero |
