# Execution Modes

Alfil supports five execution modes that control which files accelerable jobs analyze.

## Modes

| Mode | CLI flag | Behavior |
|---|---|---|
| **full** | *(default)* | Analyze all configured paths. Safe and complete. |
| **fast** | `--fast` | Analyze only staged files within configured paths. Ideal for pre-commit hooks. |
| **fast-branch** | `--fast-branch` | Analyze files that differ between the current branch and the main branch (staged + branch diff). Ideal for CI/CD and pre-push. |
| **fast-dirty** | `--fast-dirty` | Analyze the **unified working tree**: tracked files modified vs `HEAD` (staged or unstaged) ∪ non-ignored untracked files. Ideal for AI agentic hooks and mid-review checks before committing. |
| **files** | `--files` / `--files-from` | Analyze an **explicit list of files** supplied by the operator (or a manifest written to disk). Ideal for IDE on-save, shallow CIs, and external tools that already produced a path list. See [How-To: --files / --files-from](how-to/files-flag.md). |

```mermaid
graph TD
    A{Execution mode?}
    A -->|full| B[All configured paths]
    A -->|fast| C[Only staged files<br/>within configured paths]
    A -->|fast-branch| D[Staged files +<br/>branch diff vs main]
    A -->|fast-dirty| H[Working tree diff vs HEAD<br/>∪ untracked non-ignored]
    A -->|files| G[Explicit user-supplied list<br/>--files / --files-from<br/>filtered by --exclude-pattern]
    C -->|No staged files<br/>match paths| E[Job skipped]
    D -->|Cannot compute diff<br/>e.g. shallow clone| F{fast-branch-fallback?}
    F -->|full| B
    F -->|fast| C
    H -->|Clean working tree| E
    G -->|No supplied files<br/>match paths| E
```

## Which jobs are accelerable?

When running with `--fast`, `--fast-branch`, `--fast-dirty` or `--files` / `--files-from`, Alfil replaces the `paths` of accelerable jobs with only the relevant files. Jobs with no matching files are **skipped entirely** (with reason `"no input files match its paths"` in files mode). Non-accelerable jobs (phpunit, paratest, pest, phpcpd, script) ignore the file list and run with their original `paths`.

| Type | Accelerable by default | Reason |
|---|---|---|
| phpstan, phpcs, phpcbf, phpmd, parallel-lint, psalm, php-cs-fixer, pint, rector | **Yes** | Analyze individual source files |
| phpunit, paratest, pest, phpcpd, script | **No** | phpunit, paratest and pest run tests (not source), phpcpd needs the full codebase for duplication detection, script takes no paths |
| custom | **No** | Opt-in via `accelerable: true` in structured mode |

An accelerable job only receives the files its tool reads. A `README.md` or a `composer.json` under `src/` changes nothing for phpstan, so it is left out of the list instead of making phpstan fail on it:

| Type | Files it receives |
|---|---|
| phpstan, psalm, rector, php-cs-fixer, pint | `.php` |
| parallel-lint | `.php`, `.phtml`, `.php3`, `.php4`, `.php5`, `.phpt` |
| phpcs, phpcbf | every file with an extension: the tool picks by extension itself. A file without one (`bin/console`, a hook script) or whose name starts with a dot (`.gitignore`) is left out, because PHPCS 4 analyzes such a file when it is named on the command line |
| phpmd, custom | every file: the tool picks by extension itself, or the script decides |

The extension is compared in any case (`.PHP` counts). When nothing is left, the job is skipped as when no file is under its `paths`. If your phpstan reads other extensions (`fileExtensions` in its `.neon`), those files are only analyzed in `full` mode.

You can override the default for any job:

```php
// Disable acceleration for a specific phpstan job
'phpstan_full' => [
    'type'        => 'phpstan',
    'paths'       => ['src'],
    'accelerable' => false,  // always analyzes full paths, even with --fast
],

// Enable acceleration for a custom job
'eslint_src' => [
    'type'             => 'custom',
    'executable-path'  => 'npx eslint',
    'paths'            => ['resources/js'],
    'accelerable'      => true,  // opt-in for --fast path filtering
],
```

Deleted files (staged with `git rm`) are automatically excluded — no tool receives a path to a file that no longer exists.

## Where to set the mode

The mode can be set at multiple levels, from lowest to highest priority:

1. **Default** — `full`.
2. **Per-hook-ref config** — `execution` key in hook refs.
3. **Per-job config** — `execution` key in job definition.
4. **CLI flag** — `--fast`, `--fast-branch`, `--fast-dirty` applies to all jobs in the invocation.
5. **Files mode** (`--files` / `--files-from`) — CLI-only. The three fast flags (`--fast`, `--fast-branch`, `--fast-dirty`) and the two files flags (`--files`, `--files-from`) are **mutually exclusive** with each other: combining any two emits `--X and --Y are mutually exclusive` and exits 1. `--exclude-pattern` requires one of the files flags.

This allows mixing modes within the same flow:

```php
'jobs' => [
    // Always runs against all files, whatever the mode of the run
    'phpstan_src' => [
        'type'        => 'phpstan',
        'paths'       => ['src'],
        'accelerable' => false,
    ],
    // Follows the invocation mode
    'phpcs_src' => [
        'type'     => 'phpcs',
        'paths'    => ['src'],
        'standard' => 'PSR12',
    ],
],
```

Hook refs can also specify a mode:

```php
'hooks' => [
    'pre-commit' => [
        ['flow' => 'qa', 'execution' => 'fast'],          // staged files only
    ],
    'pre-push' => [
        ['flow' => 'qa', 'execution' => 'fast-branch'],   // branch diff
    ],
],
```

!!! important "`pre-commit` runs in `full` unless you say otherwise"
    No event turns a fast mode on by itself: without `execution`, a `pre-commit` hook analyzes every configured path. Declare `'execution' => 'fast'` to review only the staged files, above all when the flow has fixers: in `full` they rewrite files that are not part of the commit.

## What a job knows about the mode

A job receives the files to analyze as arguments. A script of yours that needs the lines that changed also has to know what to compare them with, and that depends on the mode. Every job finds it in its environment:

| Mode | `ALFIL_EXECUTION_MODE` | `ALFIL_DIFF_BASE` |
|---|---|---|
| full | `full` | *(not set)* |
| fast | `fast` | `HEAD` |
| fast-dirty | `fast-dirty` | `HEAD` |
| fast-branch | `fast-branch` | The commit where the branch left the main one |
| files | `files` | *(not set)* |

It is the mode the job runs in: when `fast-branch` [falls back](#fast-branch-fallback), it says `full` or `fast`.

```bash
#!/bin/sh
# scripts/added-lines.sh: what each file adds, whatever the mode
case "$ALFIL_EXECUTION_MODE" in
    fast | fast-branch) git diff --cached "$ALFIL_DIFF_BASE" -- "$@" ;;   # what is staged
    fast-dirty)         git diff "$ALFIL_DIFF_BASE" -- "$@"               # what is in the working tree
                        git ls-files --others --exclude-standard -- "$@" |   # and the untracked files, whole
                            while IFS= read -r file; do cat "$file"; done ;;
    *)                  find "$@" -type f -exec cat {} + ;;               # no base: the whole files
esac
```

In `full` mode the job receives its `paths` as they are written, so a script has to expect directories as well as files.

With an `executable-prefix` that runs the job in a container, the variables reach the prefix command and not the container: pass them on with, for example, `docker exec -e ALFIL_EXECUTION_MODE -e ALFIL_DIFF_BASE app`.

## Fast-branch fallback

In a shallow clone, Alfil first fetches the missing history from `origin` in steps, up to 1,250 commits of each branch and 60 seconds in total, until it finds where the branch started. A clone that already has that commit is never fetched.

When `--fast-branch` still cannot compute the diff (the branch started further back, the remote cannot be reached, the main branch is unknown), the `fast-branch-fallback` option determines the behavior:

| Value | Behavior |
|---|---|
| `'full'` (default) | Falls back to analyzing all configured paths. |
| `'fast'` | Falls back to analyzing only staged files. |

```php
'flows' => [
    'options' => [
        'main-branch'          => 'main',   // auto-detected if omitted
        'fast-branch-fallback' => 'fast',   // fall back to staged files
    ],
],
```

The run says so once, on stderr and in the `warnings` of `--format=json`, with the reason. `executionMode` in that report is still `"fast-branch"`, the mode that was asked for:

```
Warning: fast-branch: no common ancestor with origin/main (not in the last 1250 commits of each branch). Running full.
```

| Reason | What it means |
|---|---|
| `not in the last 1250 commits of each branch` | The branch started further back than Alfil fetches. |
| `fetching from origin took more than 60s` | The remote is slow or does not answer. |
| `could not fetch main from origin` | No remote, no network, no permission, or no such branch in the remote. |
| `the branches share no history` | The clone has both branches and they have no commit in common. |
| `no main branch to compare with` | Alfil does not know which one it is. Set [`main-branch`](configuration/options.md#available-options). |
| `git diff against the common ancestor with origin/main failed` | The ancestor was found, and git could not compare with it. |

## Committing a merge

When a merge stops on a conflict, everything the other branch brings is staged next to the files you resolve, and it was already reviewed there. While the merge is in progress, `fast` and `fast-dirty` review only what the merge itself changes:

| File | Reviewed |
|---|---|
| Comes as it is from the branch being merged | no |
| Had a conflict, whatever it was resolved with: your version, theirs or a mix | yes |
| Changed on both sides and merged by git without a conflict | yes |
| Edited by hand during the merge, or added to it | yes |
| Untracked (`--fast-dirty`) | yes |

In a merge of several branches, a file is left out when it is the same as in any of them. `fast-branch` leaves the same ones out of the staged files it adds to the diff. The run says on stderr how many files it leaves out.

The jobs that take no files (`phpunit`, `script`…) run as with any other change, also when the merge brings every file as it is: there is nothing to review, but something did change.

`only-files` and `exclude-files`, in [a hook](configuration/hooks.md#conditional-execution) or in [an entry of a flow](configuration/flows.md#per-entry-admission-rules-only-files-exclude-files), look at everything the merge brings. With `'only-files' => ['src/**']`, the tests run when the other branch changes `src/`, even if the only conflict was in the README. What is admitted that way still reviews only the files of the table.

A file that comes as it is can still break against your branch: it may call something you removed. That is for the CI of the merge to catch. To review everything before committing, as up to 4.1:

```php
'flows' => [
    'options' => ['merge-files' => 'all'],
],
```

This only applies to a merge that stops before its commit (a conflict, or `git merge --no-commit`):

- A merge without conflicts does not fire `pre-commit` but `pre-merge-commit`, and git has not yet recorded the merge when it runs that hook: there `fast` reviews everything the other branch brings. If the hook stops the merge, `git commit` finds it in progress and reviews only what it changes itself; the jobs that take no files run again.
- `git merge --squash` records no merge either: its commit is reviewed whole.

## Fast-dirty mode (`--fast-dirty`)

`--fast-dirty` analyzes the **unified working tree** — everything dirty vs `HEAD`, regardless of stage state, plus untracked files that are not ignored. The set is the union of:

```bash
{ git diff --name-only --diff-filter=ACMR HEAD     # tracked: staged or unstaged, excluding deletions
  git ls-files --others --exclude-standard         # untracked, respecting .gitignore
} | sort -u
```

`--diff-filter=ACMR` keeps **A**dded, **C**opied, **M**odified and **R**enamed entries (renames surface as the destination) and drops **D**eleted ones, so every path handed to a linter exists on disk.

### When to use it

- **AI agentic hooks** (Claude Code, Cursor, Cline, Copilot agent…). The agent edits files without staging them and you want the **same** flow that runs at pre-commit — typically with `--format=json` to save tokens. Before `--fast-dirty` each hook needed a few lines of bash to compute the list and feed `--files`; now it's a single flag.
- **Mid-review without committing**. The typical `voy a revisar lo que llevo antes de commitear` iteration. Avoids `git add -A && --fast` (pollutes the stage) and hand-rolled `--files`.

### Clean working tree

If the working tree is clean, **every job is skipped** — accelerable or not — with `no changes to validate` and the run exits **0**. There is no fallback to `full` — that would surprise the post-commit "nothing to validate" semantics that motivate the mode. Non-accelerable jobs (phpunit, phpcpd…) only run with their original `paths` when the working tree has changes.

### Untracked files

Untracked files **are included** as long as they are not in `.gitignore`. If a scratch directory under a covered path produces noise, add it to `.gitignore`, or to `.git/info/exclude` if it is only yours. `--exclude-pattern` does not work here: it needs `--files` or `--files-from`.

### Mutually exclusive flags

`--fast-dirty` cannot be combined with `--fast`, `--fast-branch`, `--files` or `--files-from`. Each of those defines a different "input file set" semantics; combining two would be ambiguous, so the command exits 1 with a precise message (e.g. `--fast-dirty and --fast are mutually exclusive`).

### Composition with per-entry admission rules and dependencies

`fast-dirty` composes with [per-entry admission rules](configuration/flows.md#per-entry-admission-rules-only-files-exclude-files) and with [job dependencies](configuration/flows.md#job-dependencies-needs) the same way `--fast` does — the admission gate sees the unified dirty set and the `needs` propagation contract applies identically.

## Files mode (`--files` / `--files-from`)

When the input is an **explicit user-supplied list of files** (IDE on-save, a manifest written by `git diff`, shallow CIs where `--fast-branch` cannot compute a diff), use the `--files` flags instead of relying on git state.

```bash
# Single file — typical IDE on-save call
alfil flow qa --files=src/Foo.php

# Several files at once
alfil flow qa --files=src/Foo.php,src/Bar.php

# Manifest produced by an external tool
git diff --name-only origin/main...HEAD > /tmp/changed.txt
alfil flow qa --files-from=/tmp/changed.txt

# Manifest minus tests and generated code
alfil flow qa --files-from=/tmp/changed.txt \
                 --exclude-pattern='tests/**,**/Generated/**'
```

- **`--files=a,b,c`** — CSV. Paths resolve against CWD; absolute paths accepted as-is. Directories expand recursively to `.php` / `.phtml`.
- **`--files-from=PATH`** — manifest with one path per line. Tolerates comments (`#`), blanks, CRLF and UTF-8 BOM. Use it to bypass shell `ARG_MAX` limits. It has to be a file: a pipe or `/dev/stdin` is not read.
- **`--exclude-pattern=glob1,glob2`** — drop matching paths from the input list (post-expansion). Same glob syntax as hook config (`*`, `**`, `?`).

Every file reaches the tool as one argument, whatever its name carries — a space, a quote, a `$`. This holds for the files of `--fast`, `--fast-branch` and `--fast-dirty` too. A job's `paths` in the configuration file is different: it is passed to the shell as you wrote it, so a glob there still expands.

`--files` and `--files-from` are mutually exclusive. Combining files mode with `--fast`, `--fast-branch` or `--fast-dirty` is rejected with a precise error (`--files and --fast-dirty are mutually exclusive`) and exits 1. `conf:check` rejects `files` / `files-from` declared in `flow.options` or in a job — they are CLI-only by design (volatile per invocation).

When files mode is active, JSON v2 sets `executionMode: "files"` and adds a root `inputFiles` block plus a per-job `inputFiles` slice on accelerable jobs. See [How-To: --files / --files-from](how-to/files-flag.md) for the full reference and [Output formats: Input files block](how-to/output-formats.md#input-files-block) for the JSON shape.
