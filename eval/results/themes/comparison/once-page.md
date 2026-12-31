# Results: `themes once`

Every figure on this page is read from the results file. Figures are rounded to three decimal places, half to even; the results file holds them unrounded. Counts, the seed and hashes are shown as stored. The status column says how a figure was obtained. A character that could break a table is written as an escape.

## Run

| Field | Value |
| --- | --- |
| Package | `scorefiles` `0.1.0` |
| Task | `grouping` |
| Design file | `design.json` |
| Design file `sha256` | `d028a295950d9fe7b87a9c392ba03accf042f0368a88d0049ae6150c74418a40` |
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
| `predictions` | `layer-own` | `once-layer-own.jsonl` | 4990 | `3981b9b191c4b22301d843d37355e8dddc2302d2145d6ecb989656972c458330` |
| `predictions` | `layer-standard` | `once-layer-standard.jsonl` | 4990 | `940fde8a458e316ac5460d4b7fb4f602c49d3a98fffb2016ffaa3d4445a1af44` |
| `predictions` | `layer-plain` | `once-layer-plain.jsonl` | 4990 | `debec677a0102ab802dd07576f625f0d0e9cb6cc743a6fe915894fa54a730284` |
| `predictions` | `app-own` | `once-app-own.jsonl` | 4990 | `2d7516a7e6a591141a2d5f64888e2662d765749cc23f6da7eb6c79130a440547` |
| `predictions` | `app-standard` | `once-app-standard.jsonl` | 4990 | `d73c1836438bc57ca878545ef9eb030dddba0c2e2444dc29be7903f1d25fbd67` |
| `predictions` | `app-plain` | `once-app-plain.jsonl` | 4990 | `5584a7022e88ed65aab40894ee989b46d3847ad1a194530047cd69107408c16e` |
| `predictions` | `standard` | `once-standard.jsonl` | 4990 | `8082a74ee66a6582e520a3beb02d88c11e90a40b418d905965f48dae0263fce8` |
| `predictions` | `kmeans-own` | `once-kmeans-own.jsonl` | 4990 | `95dcd96563151b8193927b856171e6d68c33a07edc9ce7fc431f9ee2e4d3d751` |
| `predictions` | `kmeans-standard` | `once-kmeans-standard.jsonl` | 4990 | `425e2a3a5e125f33a9c3ebcc9652522c8e7bd0620e0d6d20b5fcf475e95c4a88` |
| `predictions` | `kmeans-plain` | `once-kmeans-plain.jsonl` | 4990 | `e10e6cfaae02ad1abf2a7f2b77ddf694aa0c7d776640eecec7e467ca237e37df` |
| `predictions` | `kmeans-app-own` | `once-kmeans-app-own.jsonl` | 4990 | `9d3813d2fd2a2b47ad5783bd41c6bb4a06dfb7a908851cf66d7995c1461693b7` |
| `predictions` | `kmeans-app-standard` | `once-kmeans-app-standard.jsonl` | 4990 | `6383c855cc2b090d79221a036ef121ff874337623db2c407ab2a0da076910162` |
| `predictions` | `kmeans-app-plain` | `once-kmeans-app-plain.jsonl` | 4990 | `e80afd41de0cab0b10dfa4b65cec13399e02db32ec561d4d8bf7db8835e8d1ae` |
| `predictions` | `kmeans-standard-alone` | `once-kmeans-standard-alone.jsonl` | 4990 | `425e2a3a5e125f33a9c3ebcc9652522c8e7bd0620e0d6d20b5fcf475e95c4a88` |

## System `layer-own`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `v_measure` | 0.717 | 0.718 | 0.732 | 4990 | `measured` |
| `homogeneity` | 0.720 | 0.718 | 0.736 | 4990 | `measured` |
| `completeness` | 0.714 | 0.716 | 0.729 | 4990 | `measured` |
| `purity` | 0.578 | 0.573 | 0.597 | 4990 | `measured` |
| `unassigned_share` | 0.105 | 0.096 | 0.113 | 4990 | `measured` |

| Count | Value |
| --- | --- |
| `items` | 4990 |
| `unassigned` | 522 |
| `reference_groups` | 77 |
| `predicted_groups` | 163 |

## System `layer-standard`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `v_measure` | 0.761 | 0.762 | 0.776 | 4990 | `measured` |
| `homogeneity` | 0.794 | 0.793 | 0.811 | 4990 | `measured` |
| `completeness` | 0.731 | 0.734 | 0.745 | 4990 | `measured` |
| `purity` | 0.728 | 0.719 | 0.742 | 4990 | `measured` |
| `unassigned_share` | 0.123 | 0.115 | 0.133 | 4990 | `measured` |

| Count | Value |
| --- | --- |
| `items` | 4990 |
| `unassigned` | 616 |
| `reference_groups` | 77 |
| `predicted_groups` | 166 |

## System `layer-plain`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `v_measure` | 0.575 | 0.570 | 0.590 | 4990 | `measured` |
| `homogeneity` | 0.484 | 0.477 | 0.500 | 4990 | `measured` |
| `completeness` | 0.706 | 0.706 | 0.720 | 4990 | `measured` |
| `purity` | 0.360 | 0.351 | 0.377 | 4990 | `measured` |
| `unassigned_share` | 0.396 | 0.382 | 0.410 | 4990 | `measured` |

| Count | Value |
| --- | --- |
| `items` | 4990 |
| `unassigned` | 1978 |
| `reference_groups` | 77 |
| `predicted_groups` | 107 |

## System `app-own`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `v_measure` | 0.656 | 0.655 | 0.672 | 4990 | `measured` |
| `homogeneity` | 0.616 | 0.612 | 0.632 | 4990 | `measured` |
| `completeness` | 0.703 | 0.704 | 0.718 | 4990 | `measured` |
| `purity` | 0.453 | 0.446 | 0.472 | 4990 | `measured` |
| `unassigned_share` | 0.157 | 0.148 | 0.168 | 4990 | `measured` |

| Count | Value |
| --- | --- |
| `items` | 4990 |
| `unassigned` | 785 |
| `reference_groups` | 77 |
| `predicted_groups` | 122 |

## System `app-standard`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `v_measure` | 0.617 | 0.620 | 0.637 | 4990 | `measured` |
| `homogeneity` | 0.565 | 0.566 | 0.585 | 4990 | `measured` |
| `completeness` | 0.681 | 0.685 | 0.701 | 4990 | `measured` |
| `purity` | 0.420 | 0.412 | 0.439 | 4990 | `measured` |
| `unassigned_share` | 0.169 | 0.158 | 0.179 | 4990 | `measured` |

| Count | Value |
| --- | --- |
| `items` | 4990 |
| `unassigned` | 843 |
| `reference_groups` | 77 |
| `predicted_groups` | 63 |

## System `app-plain`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `v_measure` | 0.648 | 0.648 | 0.665 | 4990 | `measured` |
| `homogeneity` | 0.596 | 0.593 | 0.613 | 4990 | `measured` |
| `completeness` | 0.709 | 0.711 | 0.727 | 4990 | `measured` |
| `purity` | 0.425 | 0.419 | 0.444 | 4990 | `measured` |
| `unassigned_share` | 0.155 | 0.146 | 0.165 | 4990 | `measured` |

| Count | Value |
| --- | --- |
| `items` | 4990 |
| `unassigned` | 775 |
| `reference_groups` | 77 |
| `predicted_groups` | 117 |

## System `standard`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `v_measure` | 0.761 | 0.762 | 0.776 | 4990 | `measured` |
| `homogeneity` | 0.794 | 0.793 | 0.811 | 4990 | `measured` |
| `completeness` | 0.731 | 0.734 | 0.745 | 4990 | `measured` |
| `purity` | 0.728 | 0.719 | 0.742 | 4990 | `measured` |
| `unassigned_share` | 0.123 | 0.115 | 0.133 | 4990 | `measured` |

| Count | Value |
| --- | --- |
| `items` | 4990 |
| `unassigned` | 616 |
| `reference_groups` | 77 |
| `predicted_groups` | 166 |

## System `kmeans-own`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `v_measure` | 0.787 | 0.791 | 0.803 | 4990 | `measured` |
| `homogeneity` | 0.825 | 0.828 | 0.841 | 4990 | `measured` |
| `completeness` | 0.752 | 0.756 | 0.768 | 4990 | `measured` |
| `purity` | 0.722 | 0.716 | 0.739 | 4990 | `measured` |
| `unassigned_share` | 0.000 | 0.000 | 0.000 | 4990 | `measured` |

| Count | Value |
| --- | --- |
| `items` | 4990 |
| `unassigned` | 0 |
| `reference_groups` | 77 |
| `predicted_groups` | 163 |

## System `kmeans-standard`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `v_measure` | 0.789 | 0.792 | 0.804 | 4990 | `measured` |
| `homogeneity` | 0.829 | 0.832 | 0.844 | 4990 | `measured` |
| `completeness` | 0.753 | 0.757 | 0.768 | 4990 | `measured` |
| `purity` | 0.724 | 0.718 | 0.741 | 4990 | `measured` |
| `unassigned_share` | 0.000 | 0.000 | 0.000 | 4990 | `measured` |

| Count | Value |
| --- | --- |
| `items` | 4990 |
| `unassigned` | 0 |
| `reference_groups` | 77 |
| `predicted_groups` | 166 |

## System `kmeans-plain`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `v_measure` | 0.775 | 0.778 | 0.790 | 4990 | `measured` |
| `homogeneity` | 0.783 | 0.785 | 0.799 | 4990 | `measured` |
| `completeness` | 0.767 | 0.770 | 0.783 | 4990 | `measured` |
| `purity` | 0.657 | 0.649 | 0.673 | 4990 | `measured` |
| `unassigned_share` | 0.000 | 0.000 | 0.000 | 4990 | `measured` |

| Count | Value |
| --- | --- |
| `items` | 4990 |
| `unassigned` | 0 |
| `reference_groups` | 77 |
| `predicted_groups` | 107 |

## System `kmeans-app-own`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `v_measure` | 0.779 | 0.782 | 0.795 | 4990 | `measured` |
| `homogeneity` | 0.796 | 0.799 | 0.812 | 4990 | `measured` |
| `completeness` | 0.762 | 0.765 | 0.779 | 4990 | `measured` |
| `purity` | 0.681 | 0.673 | 0.698 | 4990 | `measured` |
| `unassigned_share` | 0.000 | 0.000 | 0.000 | 4990 | `measured` |

| Count | Value |
| --- | --- |
| `items` | 4990 |
| `unassigned` | 0 |
| `reference_groups` | 77 |
| `predicted_groups` | 122 |

## System `kmeans-app-standard`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `v_measure` | 0.732 | 0.732 | 0.746 | 4990 | `measured` |
| `homogeneity` | 0.686 | 0.685 | 0.700 | 4990 | `measured` |
| `completeness` | 0.785 | 0.786 | 0.800 | 4990 | `measured` |
| `purity` | 0.499 | 0.489 | 0.516 | 4990 | `measured` |
| `unassigned_share` | 0.000 | 0.000 | 0.000 | 4990 | `measured` |

| Count | Value |
| --- | --- |
| `items` | 4990 |
| `unassigned` | 0 |
| `reference_groups` | 77 |
| `predicted_groups` | 63 |

## System `kmeans-app-plain`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `v_measure` | 0.775 | 0.778 | 0.791 | 4990 | `measured` |
| `homogeneity` | 0.789 | 0.792 | 0.805 | 4990 | `measured` |
| `completeness` | 0.762 | 0.765 | 0.778 | 4990 | `measured` |
| `purity` | 0.669 | 0.662 | 0.686 | 4990 | `measured` |
| `unassigned_share` | 0.000 | 0.000 | 0.000 | 4990 | `measured` |

| Count | Value |
| --- | --- |
| `items` | 4990 |
| `unassigned` | 0 |
| `reference_groups` | 77 |
| `predicted_groups` | 117 |

## System `kmeans-standard-alone`

| Measure | Figure | Interval low | Interval high | Items | Status |
| --- | --- | --- | --- | --- | --- |
| `v_measure` | 0.789 | 0.792 | 0.804 | 4990 | `measured` |
| `homogeneity` | 0.829 | 0.832 | 0.844 | 4990 | `measured` |
| `completeness` | 0.753 | 0.757 | 0.768 | 4990 | `measured` |
| `purity` | 0.724 | 0.718 | 0.741 | 4990 | `measured` |
| `unassigned_share` | 0.000 | 0.000 | 0.000 | 4990 | `measured` |

| Count | Value |
| --- | --- |
| `items` | 4990 |
| `unassigned` | 0 |
| `reference_groups` | 77 |
| `predicted_groups` | 166 |

## Difference: `layer-own` minus `kmeans-own`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `v_measure` | -0.070 | -0.078 | -0.066 | 4990 | `measured` | the interval excludes zero |
| `homogeneity` | -0.105 | -0.115 | -0.098 | 4990 | `measured` | the interval excludes zero |
| `completeness` | -0.039 | -0.045 | -0.034 | 4990 | `measured` | the interval excludes zero |
| `purity` | -0.144 | -0.156 | -0.129 | 4990 | `measured` | the interval excludes zero |
| `unassigned_share` | 0.105 | 0.096 | 0.113 | 4990 | `measured` | the interval excludes zero |

## Difference: `layer-standard` minus `kmeans-standard`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `v_measure` | -0.028 | -0.035 | -0.023 | 4990 | `measured` | the interval excludes zero |
| `homogeneity` | -0.035 | -0.045 | -0.029 | 4990 | `measured` | the interval excludes zero |
| `completeness` | -0.022 | -0.029 | -0.018 | 4990 | `measured` | the interval excludes zero |
| `purity` | 0.004 | -0.011 | 0.012 | 4990 | `measured` | did not establish a difference |
| `unassigned_share` | 0.123 | 0.115 | 0.133 | 4990 | `measured` | the interval excludes zero |

## Difference: `layer-plain` minus `kmeans-plain`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `v_measure` | -0.200 | -0.213 | -0.195 | 4990 | `measured` | the interval excludes zero |
| `homogeneity` | -0.298 | -0.314 | -0.292 | 4990 | `measured` | the interval excludes zero |
| `completeness` | -0.061 | -0.070 | -0.056 | 4990 | `measured` | the interval excludes zero |
| `purity` | -0.298 | -0.312 | -0.281 | 4990 | `measured` | the interval excludes zero |
| `unassigned_share` | 0.396 | 0.382 | 0.410 | 4990 | `measured` | the interval excludes zero |

## Difference: `app-own` minus `kmeans-app-own`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `v_measure` | -0.123 | -0.132 | -0.117 | 4990 | `measured` | the interval excludes zero |
| `homogeneity` | -0.180 | -0.192 | -0.174 | 4990 | `measured` | the interval excludes zero |
| `completeness` | -0.060 | -0.067 | -0.054 | 4990 | `measured` | the interval excludes zero |
| `purity` | -0.228 | -0.241 | -0.212 | 4990 | `measured` | the interval excludes zero |
| `unassigned_share` | 0.157 | 0.148 | 0.168 | 4990 | `measured` | the interval excludes zero |

## Difference: `app-standard` minus `kmeans-app-standard`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `v_measure` | -0.115 | -0.119 | -0.102 | 4990 | `measured` | the interval excludes zero |
| `homogeneity` | -0.121 | -0.127 | -0.108 | 4990 | `measured` | the interval excludes zero |
| `completeness` | -0.105 | -0.108 | -0.092 | 4990 | `measured` | the interval excludes zero |
| `purity` | -0.079 | -0.090 | -0.064 | 4990 | `measured` | the interval excludes zero |
| `unassigned_share` | 0.169 | 0.158 | 0.179 | 4990 | `measured` | the interval excludes zero |

## Difference: `app-plain` minus `kmeans-app-plain`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `v_measure` | -0.128 | -0.137 | -0.121 | 4990 | `measured` | the interval excludes zero |
| `homogeneity` | -0.193 | -0.205 | -0.186 | 4990 | `measured` | the interval excludes zero |
| `completeness` | -0.053 | -0.059 | -0.045 | 4990 | `measured` | the interval excludes zero |
| `purity` | -0.244 | -0.256 | -0.228 | 4990 | `measured` | the interval excludes zero |
| `unassigned_share` | 0.155 | 0.146 | 0.165 | 4990 | `measured` | the interval excludes zero |

## Difference: `standard` minus `kmeans-standard-alone`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `v_measure` | -0.028 | -0.035 | -0.023 | 4990 | `measured` | the interval excludes zero |
| `homogeneity` | -0.035 | -0.045 | -0.029 | 4990 | `measured` | the interval excludes zero |
| `completeness` | -0.022 | -0.029 | -0.018 | 4990 | `measured` | the interval excludes zero |
| `purity` | 0.004 | -0.011 | 0.012 | 4990 | `measured` | did not establish a difference |
| `unassigned_share` | 0.123 | 0.115 | 0.133 | 4990 | `measured` | the interval excludes zero |

## Difference: `layer-own` minus `layer-standard`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `v_measure` | -0.044 | -0.051 | -0.036 | 4990 | `measured` | the interval excludes zero |
| `homogeneity` | -0.074 | -0.084 | -0.063 | 4990 | `measured` | the interval excludes zero |
| `completeness` | -0.017 | -0.023 | -0.010 | 4990 | `measured` | the interval excludes zero |
| `purity` | -0.151 | -0.160 | -0.130 | 4990 | `measured` | the interval excludes zero |
| `unassigned_share` | -0.019 | -0.031 | -0.007 | 4990 | `measured` | the interval excludes zero |

## Difference: `app-own` minus `app-standard`

Paired bootstrap on the same items.

| Measure | Difference | Interval low | Interval high | Items | Status | Reading |
| --- | --- | --- | --- | --- | --- | --- |
| `v_measure` | 0.039 | 0.027 | 0.042 | 4990 | `measured` | the interval excludes zero |
| `homogeneity` | 0.051 | 0.037 | 0.056 | 4990 | `measured` | the interval excludes zero |
| `completeness` | 0.022 | 0.011 | 0.025 | 4990 | `measured` | the interval excludes zero |
| `purity` | 0.032 | 0.020 | 0.046 | 4990 | `measured` | the interval excludes zero |
| `unassigned_share` | -0.012 | -0.023 | 0.002 | 4990 | `measured` | did not establish a difference |
