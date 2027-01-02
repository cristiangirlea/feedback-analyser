# Evaluation

The app predicts. The tool in this folder builds inputs and matches each answer to its
reference. The scorer in `packages/evaluation` writes the results and the page. See
[masking](masking/README.md), [sentiment](sentiment/README.md), [aspects](aspects/README.md),
[themes](themes/README.md), [retrieval](retrieval/README.md), [answers](answers/README.md) and
[investigations](investigations/README.md) for the designs and
[scripts](../scripts/README.md) for the runs.

The [question set](questions/README.md) uses checked questions about product reviews for
retrieval and answers. A maintainer keeps the held-out part outside the checkout.

The cache is `eval/data/` by default. Keep the public texts and raw predictions in the cache
and the run's volume. Only the results, pages, records and the lists of invented spans go
under `eval/results/`. Themes also publishes the category and group labels in
`labels.csv` and keeps the scorer's full results in compressed JSON. The records give the checkout's HEAD, the images,
seeds, counts, settings, dates, model files and the hash of each prediction file.
Investigations run once per alert. For the other experiments the first run supplies the
scores. The other two check repeatability. Intervals use 1,000 paired bootstrap resamples
with seed 402 and a level of 95%.

The optional client runs outside the images. Prepare the aspect input with Python
3.10 or later using `python eval/experiments.py prepare aspects --data eval/data --work "$WORK"`.
See the aspect design for the request and resume commands. Keep the input, client journal,
answers and any hand-reading sample outside version control. The fixture uses invented
messages and the demo worker to check the joins, feed and result files. It publishes
no measurements. Only the maintainer runs the public experiments and chooses defaults.
