# scripts

- `check.sh` is what CI runs; each part adds its steps there.
- `check_repo.py` holds the repository checks that `check.sh` calls.
- `fetch_data.py` fetches and verifies the pinned public datasets (see `docs/data.md`).
- `demo_seed.sh` loads the demo workspace into a running stack (below).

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
2. checks that the `app` service is running;
3. copies the file into the app container's `/tmp`, under a name of the run's own;
4. runs `php artisan demo:seed --owner=EMAIL --file=<copy> --wait` there (see the app's README,
   "Queue and console");
5. removes the copy, on every exit.

- `--owner` is the email of an account that already exists. It becomes the owner of the demo
  workspace. The script and the command create no account, set no password and print no secret.
- `--rows` is how many rows to import: 10,000 unless given, at most the file's 26,872. The rows are
  a sample taken with a fixed seed, so the same number gives the same rows on every run.
- `--timeout` (or `DEMO_SEED_TIMEOUT`) is how long the command follows the import: 1800 seconds
  unless given.
- **Running it again adds nothing.** The same `--rows` gives the same file, which the import answers
  with the earlier import. Another `--rows` is another file and a second import in the same
  workspace.
- **The bridge must be running**, with its models fetched: masking goes through it as for any
  upload. If masking pauses for the bridge, or a row holds the import for a person, the script says
  so and exits with status 3; past the time limit it exits with status 4. In both cases the import
  goes on in the queue, and running the script again follows it.

**What the demo workspace holds.** A workspace named "Demo: Bitext customer support", marked as the
demo's so a later run finds it again and never a workspace a person made, with one source, "Bitext
customer support sample". Each row is a comment: the `instruction` column is the text, masked by
the bridge like any upload, and `category` and `intent` are its two labels. The text is synthetic:
written for the dataset, not by customers. The dataset has no id, date, rating or language, so
the comments have none, and nothing that needs dates (trends over time) has anything to show.

**Licence and attribution.** The data is published by Bitext under the CDLA-Sharing-1.0 licence,
as `docs/data.md` records. Credit Bitext as the publisher; any copy of the data that is shared,
such as a dump of the demo workspace, keeps the CDLA-Sharing-1.0 terms.
