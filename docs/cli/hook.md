# alfil hook

Install or remove git hooks.

## Install hooks

```
alfil hook [options]
```

For each event defined in the [`hooks` section of the configuration](../configuration/hooks.md), Alfil:

1. Creates a `.alfil/hooks/<event>` script file.
2. Runs `git config core.hooksPath .alfil/hooks`.

A project whose hooks were installed before 4.1 has them in `.githooks/`. `alfil hook` keeps writing there — it is usually run unattended, from Composer's scripts, in every clone, so it never relocates anything by itself — and says the directory is deprecated. See [Moving the hooks](#moving-the-hooks-from-githooks).

The generated scripts are universal and identical — each one calls `alfil hook:run <event>`, which resolves the event to its configured flows/jobs. The command prefix is taken from [`hooks.command`](../configuration/hooks.md) in the config (defaults to `php vendor/bin/alfil`).

When you install with `--config=<file>`, the scripts also carry `--config` with that file's path **relative to the repository root**, so every trigger runs the configuration the hooks were installed from — not whatever `alfil.php` the current directory resolves to. Git runs hooks from the top level of the working tree, so the relative path works in every clone that commits the hooks directory. A file outside the repository can only be baked as an absolute path; the install warns that other clones will not have it.

An explicit `--config` that cannot be used — the path does not exist, the file is a v2 or YAML configuration, or it does not return an array — is an error: the command prints it, exits 1 and installs nothing. The minimal `.git/hooks/` install described under [Legacy mode](#legacy-mode) only applies when there is no `--config` and no `alfil.php` in the default locations.

A configuration that reads but does not validate — the errors [`conf:check`](conf-check.md) reports and `hook:run` refuses to run — is not installed either: the errors are printed and the command exits 1. Validation warnings, such as a `hooks.command` that still calls the removed `githooks` binary, are printed before the install line.

```bash
alfil hook                  # Install all configured hooks
alfil hook --config=qa/alfil.php   # Hooks run qa/alfil.php on every trigger
alfil hook --legacy         # Install pre-commit in .git/hooks/ (Git < 2.9)
alfil hook pre-push --legacy  # Install specific hook in .git/hooks/
```

!!! tip
    The `.alfil/hooks/` directory should be committed to version control. The scripts are universal: changing the flows or jobs of an event needs nothing. Run `alfil hook` again when you add an event, change `hooks.command`, or move or rename the file they were installed with via `--config`.

### Legacy mode

The `--legacy` flag installs hooks by copying a script to `.git/hooks/`. This is needed for environments with Git < 2.9 which does not support `core.hooksPath`. You can also pass a custom script file:

```bash
alfil hook pre-commit MyCustomPrecommit.php --legacy
```

## Remove hooks

```
alfil hook:clean [options]
```

```bash
alfil hook:clean                     # Remove the installed hooks + unset core.hooksPath
alfil hook:clean --legacy            # Remove pre-commit from .git/hooks/
alfil hook:clean pre-push --legacy   # Remove specific hook from .git/hooks/
```

Without `--legacy`, removes the hook scripts of `.alfil/hooks/` and of `.githooks/`, whichever the project has, and unsets `core.hooksPath`. Anything else in those directories is left alone — the run history a version before 4.1 wrote to `.githooks/history/`, to begin with — and a directory is removed only when nothing is left in it. With `--legacy`, removes individual hooks from `.git/hooks/`.

## Moving the hooks from `.githooks/`

Until 4.0 the hooks lived in `.githooks/`. That directory is deprecated and will no longer be used in 5.0; until then it works exactly as before, and [`status`](status.md), [`conf:check`](conf-check.md) and `alfil hook` remind you of it. Moving is two commands and a commit:

```bash
alfil hook:clean     # removes the scripts from .githooks/, leaves the rest of it alone
alfil hook           # no installation left there: installs in .alfil/hooks/
git add -A .alfil/hooks
git add -A .githooks # records the removed scripts; skip it if they were never committed
git commit -m "chore: move the git hooks to .alfil/hooks"
```

Which directory is used is decided by what is on disk: `.alfil/hooks/` when it exists; otherwise `.githooks/` when it holds a hook; otherwise `.alfil/hooks/`. So the other clones need nothing special: once they pull the commit, their next `alfil hook` points `core.hooksPath` at the new directory, and until then `status` tells them to run it.

Do not move the directory with `git mv .githooks .alfil/hooks`: it would take the untracked run history in `.githooks/history/` along, to a place where nothing reads it. Left where it is, that history keeps being read by [`profile`](profile.md).

Until a clone runs `alfil hook` after pulling, its `core.hooksPath` points at a directory with no scripts and git runs no hook at all. [Upgrading to 4.1](../migration/to-4-1.md#the-other-clones) covers that, and moving the configuration and the run history as well.

## Internal: hook:run

```
alfil hook:run <event> [--config=<file>]
```

Executes all flows and jobs associated with a git hook event. This is the command that the universal hook script calls internally — you normally don't need to run it manually.

Every event runs in `full` mode unless the configuration says otherwise, `pre-commit` included. See [Hook ref execution mode](../configuration/hooks.md#hook-ref-execution-mode).

## See also

- [Configuration: Hooks](../configuration/hooks.md)
- [`alfil status`](status.md) — check hook installation status.
- [Getting Started: Running Your First Hook](../getting-started/first-hook.md)
