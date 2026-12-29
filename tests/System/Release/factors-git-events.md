# Factor table — the hooks, fired by git

`GitHookEventsReleaseTest`: `alfil hook` installs the scripts in a throwaway repository and git runs
them. Components: the script of `HookInstaller::buildScript()`, the signature of `HookRunCommand`,
and `HookRunner::attachMessageFile()` and `exitCode()`.

```
INVARIANTS
  I1. git stops the operation when a job of an event that comes before it fails, and only then.
  I2. Whatever git hands the hook reaches Alfil, and never makes a passing run fail.
  I3. `commit-msg` judges the message of the operation that fired it, wherever git keeps it.
```

| Factor | Classes |
|---|---|
| F1 — event | comes before the operation · comes after it |
| F2 — the job | passes · fails |
| F3 — arguments | none · a file · a file and a word · a branch · a number |
| F4 — what fires `commit-msg` | a commit (`COMMIT_EDITMSG`) · a merge (`MERGE_MSG`), its message typed or written by git |
| F5 — checkout | the repository · a worktree · a submodule (`.git` is a file in both) |

Pathological classes: a script without `"$@"`, invisible in a commit because the job falls back to
the same `.git/COMMIT_EDITMSG`; and a verdict that git never sees.

| F1 | F2 | git | HEAD |
|---|---|---|---|
| before | passes | exit 0 | moves |
| before | fails | exit ≠ 0, the output of the job is shown | stays |
| after | passes | exit 0 | moves |
| after | fails | exit 0, the output of the job is shown | moves |

| Event | Operation | F3 |
|---|---|---|
| `pre-commit` | `git commit` | none |
| `prepare-commit-msg` | `git commit -m` | `COMMIT_EDITMSG`, `message` |
| `pre-merge-commit` | `git merge --no-ff` | none |
| `pre-rebase` | `git rebase side` | `side` |
| `applypatch-msg` | `git am` | `final-commit` |
| `post-commit` | `git commit` | none |
| `post-merge` | `git merge --no-ff` | `0` |

| Rows | Test |
|---|---|
| F1 × F2, each event with its F3 | `git_stops_the_operation_only_when_a_job_that_runs_before_it_fails` |
| F4 × message {valid, invalid}, with the opposite one left in `COMMIT_EDITMSG` | `commit_msg_judges_the_message_of_the_operation_that_fired_it` |
| F5 × {the job fails, invalid message, both right} | `the_hooks_installed_in_a_worktree_or_a_submodule_guard_its_commits` |

Not here: `pre-push`.
