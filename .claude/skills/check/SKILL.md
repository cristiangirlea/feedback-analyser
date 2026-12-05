---
name: check
description: Run what CI runs (bash scripts/check.sh) before a push or a pull request
---
Run the check from the repository root, once, in the foreground:

```bash
bash scripts/check.sh
```

It is the one command CI runs. Don't run it in the background and don't run its steps one by one.

Report the result in one line. On a failure, show the tail of the output, fix what it finds in the
files the branch touches, and run it again. A failure in a file the branch does not touch is
reported, not fixed here.

This skill does not push or merge.
