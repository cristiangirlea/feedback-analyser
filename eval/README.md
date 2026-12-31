# Evaluation

The app predicts. The tool in this folder builds inputs and matches each answer to its
reference. The scorer in `packages/evaluation` writes the results and the page. See
[masking](masking/README.md) and [sentiment](sentiment/README.md) for the designs and
[scripts](../scripts/README.md) for the runs.

The [question set](questions/README.md) uses checked questions about product reviews for
retrieval and answers. A maintainer keeps the held-out part outside the checkout.

The cache is `eval/data/` by default. Keep the public texts and raw predictions in the cache
and the run's volume. Only the results, pages, records and the lists of invented spans go
under `eval/results/`. The records give the checkout's HEAD, the images, seeds, counts,
settings, dates, model files and the hash of each prediction file. The first run supplies the
scores. The other two check repeatability. Intervals use 1,000 paired bootstrap resamples
with seed 402 and a level of 95%.
