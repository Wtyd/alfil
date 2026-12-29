# Factor tables — the files that git names

`FileUtils::getModifiedFiles()`, for `fast` and for the conditions of a hook, and `getBranchDiffFiles()`, for
`fast-branch`. With git, in `FileUtilsTest`. What a merge leaves out is in `factors-merge-files.md`, and the
files that `fast-dirty` takes, in `FileUtilsWorktreeDiffTest`.

## 1. How the commit is made × what was staged

Invariant: the hook sees the files that the commit takes, whatever the index had before.

Git gives the hook a temporary index, in `GIT_INDEX_FILE`, for `-a`, `-i` and a path.

| Edited | Staged | Commit | The hook sees |
|---|---|---|---|
| A, B | A | `git commit` | A |
| A, B, and a file new to git | nothing | `git commit -a` | A, B |
| A, B | A | `git commit B` | B |
| A, B | A | `git commit -i B` | A, B |
| A, B, `lib/L` | A | `git commit lib` | `lib/L` |
| A | nothing | `git commit --amend -a` | A |

Pathological: every row but the first, for whoever reads the index of the repository and not the one that git
gives. `FileUtilsTest::the_hook_sees_what_the_commit_takes`. That a fix gets into those commits is in
`tests/System/Release/factors-regressions.md`, 11.

## 2. What is staged × what is on disk

| Staged | On disk | Gets to a job |
|---|---|---|
| an edit | the file | yes |
| an edit, or a new file | nothing, it was deleted | no |
| a link | the link, to nowhere | no |
| a submodule that has moved | a directory | no |

`FileUtilsTest::what_is_staged_and_is_not_a_file_on_disk_does_not_get_to_the_job`.

## 3. Where the change is × `fast-branch`

| The change is | In the diff |
|---|---|
| committed in the branch | yes |
| staged | yes |
| in the working tree, not staged | no |
| in a file new to git | no |

`FileUtilsTest::the_branch_diff_adds_what_is_staged_and_nothing_else_of_the_working_tree`.
