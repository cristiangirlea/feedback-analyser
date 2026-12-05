@AGENTS.md

Claude-specific: `/check` runs the check (`bash scripts/check.sh`); use it before every push.
Path-scoped rules are in `.claude/rules/` (`app`, `web`, `analyst`, `packages`, `eval`) and load
when you touch a file under that part.
Permissions are in `.claude/settings.json`: the check and read-only git and gh are allowed, a push
asks first, and force pushes, pushes to `main`, releases and key files are denied. When a command
is denied, hand it to a maintainer; don't look for another spelling.
