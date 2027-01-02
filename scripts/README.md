# scripts

- `check.sh` is what CI runs; each part adds its steps there.
- `check_repo.py` holds the repository checks that `check.sh` calls.
  One of them refuses an image without a digest in a Dockerfile, a Compose or workflow file or a script, and two digests for one tag.
  In a script it reads the image argument of `docker pull`, `run` and `create`, and variables whose name ends in `IMAGE`.
- `fetch_data.py` fetches and verifies the pinned public datasets (see `docs/data.md`).
- `demo_seed.sh` loads the demo workspace into a running stack (below).

## Experiments

Run `bash scripts/run_experiments.sh [masking|sentiment|aspects|themes|retrieval|answers|investigations|both|all]` from a checkout with
Docker, Git and Python 3.10 or later. The default and both run masking and sentiment on
development data. All adds aspects, themes, retrieval, answers and investigations. It needs `--keep DIR` outside fixture mode.
`--held-out` requires an explicit sentiment, aspects, themes or retrieval run and requests the release split.
Set `CHECK_BRIDGE_MODELS` to an absolute
directory to keep model files between runs.
Pass `--language DIR` with the [client's](../eval/aspects/README.md) answers and records,
`sentences.jsonl`, `sentences.json`, `reviews.jsonl` and `reviews.json`, as plain files to
include the language-model column. The script fetches and verifies the
datasets, builds the app and scorer images and starts the bridge. The tool installs
the hashed scorer dependencies and Parquet reader in its image.

Except for investigations, each system predicts three times. The first round supplies the
scores. The answers experiment records changes between rounds. Other repeated experiments
give the three hashes and whether they match. The record marks the commit as modified
when Git reports changes outside `eval/results/`, including untracked files.
The script prints each results path. The first development run writes to
`eval/results/<experiment>/<set>/`. When that set already exists, the next run
writes to `eval/results/<experiment>/<run>/<set>/`. Held-out results go under
`eval/results/<experiment>/held-out/`. The script checks the template figures against
`eval/thresholds/masking.json` and exits 1 after writing the results if a bound
is missed. A failed step stops the run. The script removes its containers, network,
volume and images on exit.

`bash scripts/check_experiments.sh` uses the demo worker, templates and reviewed
comments. It checks the files, a missed name and both outcomes of a threshold check.
It also runs the invented [question set](../eval/questions/README.md) tests and verifies
the public files in the same image.
The fixture writes its files in the run volume and publishes no figures. It also
checks invented aspect offsets and a five-part feed using the demo sentiment and
embedding worker, the plain and own engines, and the standard engine only with
`CHECK_THEMES_EXTRA=1`. A themes run builds the tool with the hash-pinned bertopic
extra and runs grouping without a network.

Run `bash scripts/run_experiments.sh aspects` or supply `--language DIR` with
aspects.jsonl and aspects.json from the [client](../eval/aspects/README.md).
Run `bash scripts/run_experiments.sh themes` to tune on train and score comparison.
The script saves tuning.json before scoring and prints its path. If scoring fails,
the file stays there. A new run tunes again. To reuse a saved file, pass `--bounds FILE`
on a development themes run. The prepared tuning items and vectors must match.
Add `--sample layer-own` to write the private hand-reading page and key under
`comparison/sample/`. The design gives the command to make a sample later.
A held-out themes run checks the first published comparison's tuning.json against
its record. Run `bash scripts/run_experiments.sh themes --held-out`
only after that comparison. See the [design](../eval/themes/README.md).

Run `bash scripts/run_experiments.sh retrieval` to compare Ask's search modes on the
question set and SciFact. It tunes the refusal thresholds and starts a scratch database.
Its held-out run also needs `--private DIR`. See the [design](../eval/retrieval/README.md).

Run `bash scripts/run_experiments.sh answers --keep "$KEEP"` for three rounds of Ask
on development questions. Use an existing empty absolute directory outside any checkout
for the private scorer inputs and [hand sheet](../eval/answers/README.md). The fixture
uses its own volume. A measurement writes to `eval/results/answers/` once.

Run `bash scripts/run_experiments.sh investigations` for one run per alert with the
bundled model. Set `CHECK_LLM_MODELS` to an existing absolute directory to reuse it.
Add `--fixture` for scripted chat answers. The [design](../eval/investigations/README.md)
lists the checks and limits. Results go in `eval/results/investigations/`.

## The demo seed

```sh
bash scripts/demo_seed.sh --owner EMAIL [--rows N] [--timeout SECONDS]
```

It loads a demo workspace from the Bitext customer support file pinned in `docs/data.md`, through
the app's own upload, import and masking stages, into a running stack. It works from the
repository root, where `compose.yaml` is, with the Compose settings the stack was started with
(a relative `COMPOSE_FILE` is read from the repository root). It starts nothing and changes no
setting. In order, it:

1. fetches the pinned file with `fetch_data.py fetch --only bitext-customer-support`, which checks
   its size and SHA-256 (a mismatch stops the script before anything runs in the stack);
2. copies it into a private file of its own (mode 600, in a folder of its own under `TMPDIR`) and
   checks that copy's size and SHA-256 against the pin with `fetch_data.py verify`; a mismatch
   stops the script before any Docker call. The shared cache is not read again after this, so a
   file replaced there meanwhile is never sent;
3. checks that the `app` service is running;
4. streams that same copy into `php artisan demo:seed --owner=EMAIL --file=- --wait` in the app
   container, on the command's standard input (see the app's README, "Queue and console").
   Nothing is written into the container by the script. The command takes only the pinned file
   and refuses any other, a cut-off one included (a run stopped while it streams), before it
   touches the demo workspace;
5. removes its local copy on every exit. A copy it cannot remove is named, and the script exits
   non-zero.

- `--owner` is the email of an account that already exists. It becomes the owner of the demo
  workspace. The script and the command create no account, set no password and print no secret.
- `--rows` is how many rows to import: 10,000 unless given, at most the file's 26,872. The rows are
  a sample taken with a fixed seed, so the same number gives the same rows on every run.
- `--timeout` (or `DEMO_SEED_TIMEOUT`) is how long the command follows the import: 1800 seconds
  unless given.
- **Running it again adds nothing.** The same `--rows` gives the same file, which the import answers
  with the earlier import. Another `--rows` is another file and a second import in the same
  workspace. The one exception is on purpose: an import that **failed** is not an earlier import,
  as for any upload, so a run after a failed import starts a new one. That is how a failure is
  retried.
- **The bridge must be running**, with its models fetched: masking goes through it as for any
  upload. Exit status 3 has two cases, and the script says which:
  - **paused for the bridge**: the bridge is not answering or not set up. The import goes on by
    itself once the bridge answers; running the script again follows it.
  - **a row held for review**: masking keeps failing on one row. The import does not go on by
    itself: an owner or editor of the demo workspace must skip or resume that row, with the
    import's `skip` or `resume` endpoint (see the app's README, "Endpoints"), before the hold runs
    out. Then running the script again follows it.
- Past the time limit it exits with status 4; the import goes on in the queue, and running the
  script again follows it.
- The script keeps the command's output in its private folder to tell the two cases of status 3
  apart. If that copy cannot be written, it says so, reads nothing from it and exits non-zero (the
  command's own status, or 1 where the command succeeded); running the script again follows the
  import.

**What the demo workspace holds.** A workspace named "Demo: Bitext customer support", marked as the
demo's so a later run finds it again and never a workspace a person made, with one source, "Bitext
customer support sample", marked the same way, so a later run finds it again after a person
renamed it. Only an owner of the demo workspace can seed it. Each row is a comment: the `instruction` column is the text, masked by
the bridge like any upload, and `category` and `intent` are its two labels. The text is synthetic:
written for the dataset, not by customers. The dataset has no id, date, rating or language, so
the comments have none, and nothing that needs dates (trends over time) has anything to show.

**Licence and attribution.** The data is published by Bitext under the CDLA-Sharing-1.0 licence,
as `docs/data.md` records. Credit Bitext as the publisher; any copy of the data that is shared,
such as a dump of the demo workspace, keeps the CDLA-Sharing-1.0 terms.
