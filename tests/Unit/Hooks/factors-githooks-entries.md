# Factor table — what in `.githooks/` is a hook

```
COMPONENTE: HookStatusInspector::getInstalledEvents() and HookInstaller::clean()
INVARIANTE(S):
  I1. An installed hook is a regular file of `.githooks/` (a symlink counts as what it points
      to). Nothing else is reported by `status` or removed by `hook:clean`.
  I2. `hook:clean` always unsets `core.hooksPath`, whatever it finds in the directory.
  I3. `hook:clean` removes `.githooks/` itself only when nothing is left in it.
CLASE PATÓGENA: a directory. `.githooks/history/` is written by Alfil itself (RunHistoryStore);
  `status` listed it as an orphan, executable hook and `hook:clean` aborted on unlink() before
  removing anything.
```

| Factor | Clases de equivalencia |
|---|---|
| F1 — kind of the entry | regular file, directory, symlink to a file, symlink to a directory, broken symlink |
| F2 — its name is a configured event (`status` only) | yes, no |
| F3 — what is left after the hooks are removed (`hook:clean` only) | nothing, a directory, a dotfile, a link that is not a hook |

## Decision table — `status`

| F1 | F2 | reported as | executable |
|---|---|---|---|
| regular file | yes | `synced` | its exec bit |
| regular file | no | `orphan` | its exec bit |
| directory | yes | `missing` | false |
| directory | no | not listed | — |
| symlink to a file | yes / no | `synced` / `orphan` | the target's exec bit |
| symlink to a directory | yes / no | `missing` / not listed | — |
| broken symlink | yes / no | `missing` / not listed | — |

Test: `HookStatusInspectorTest::it_counts_only_regular_files_as_installed_hooks`.

## Decision table — `hook:clean`

Two hook scripts are installed in every row.

| also in `.githooks/` | hook scripts | the entry | `.githooks/` | `core.hooksPath` |
|---|---|---|---|---|
| nothing | removed | — | removed | unset |
| directory with a file (`history/`) | removed | kept, contents intact | kept | unset |
| empty directory | removed | kept | kept | unset |
| dotfile | removed | kept (`glob('*')` never matched it) | kept | unset |
| symlink to a directory | removed | kept | kept | unset |
| broken symlink | removed | kept | kept | unset |
| symlink to a file | removed | link removed, target intact | removed | unset |
| a directory and no hook script | — | kept | kept | unset |

Test: `HookInstallerMutationTest::clean_removes_the_hook_scripts_and_nothing_else` and
`clean_keeps_a_githooks_directory_that_holds_no_hooks`.

Not covered on purpose: `status` does not check the name of a regular file against the list of
git events, so a `README` in `.githooks/` is still an orphan.

## 4.1 · two locations — `HooksDirectory`

```
COMPONENTE: HooksDirectory::inUse(), and how `hook`, `status`, `hook:clean` and `conf:check` use it
INVARIANTE(S):
  I4. An installation made before 4.1 keeps firing after the upgrade, untouched: `.githooks` stays
      the directory in use for as long as it holds a hook and `.alfil/hooks` does not exist.
  I5. No command moves or deletes a hook on its own. `alfil hook` runs unattended in every clone
      (Composer's post-install script), so it writes where the hooks already are.
  I6. After `hook:clean` no hook of Alfil can fire, whichever directory it was in.
CLASE PATÓGENA: a `.githooks` that is not an installation — it only holds the run history, a README,
  a dotfile. Taken for one, a project that never had hooks would get them in the deprecated place.
```

Rule: `.alfil/hooks` when it is a directory; else `.githooks` when it holds a hook (a regular file
named after a git event); else `.alfil/hooks`.

| `.alfil/hooks` | `.githooks` | in use | legacy | leftover |
|---|---|---|---|---|
| — · a regular file | — · empty · only `history/` · only a subdirectory · only a dotfile · only files that are no hook · a directory named after an event · a regular file | `.alfil/hooks` | no | no |
| — · a regular file · only `.alfil/` exists | holds a hook (alone, with `history/`, beside other files) | `.githooks` | **yes** | no |
| a directory (empty or with hooks) | no hook | `.alfil/hooks` | no | no |
| a directory (empty or with hooks) | holds a hook | `.alfil/hooks` | no | **yes** |

`core.hooksPath` takes no part in the rule. `status` compares it with the directory in use: equal is
`configured`; anything else — unset, the other directory, a path of the user — is not, with the
existing `run 'alfil hook' to fix`. That is the clone that has not run `alfil hook` since the team
moved the hooks.

| Command | in use `.alfil/hooks` | in use `.githooks` (legacy) |
|---|---|---|
| `hook` | writes there; `core.hooksPath = .alfil/hooks`; with a leftover, says so and leaves it | writes there; `core.hooksPath = .githooks`; deprecation notice; `.alfil/hooks` is not created |
| `status` | its hooks only; leftover line when there is one | its hooks; deprecation line; JSON `hooksPath.legacy: true` |
| `hook:clean` | scripts of **both** removed; each directory removed when empty, `.alfil` too; `core.hooksPath` unset | same |
| `conf:check` | — | `deprecations[]` entry `hooks-directory-rename` |

Moving an installation is `alfil hook:clean` and then `alfil hook`: the first empties `.githooks` of
scripts, so the second finds no installation there. Not `git mv .githooks .alfil/hooks`: it would
take the untracked `history/` along, to a place where nothing reads it.

Tests: `HooksDirectoryTest::it_resolves_the_directory_in_use`,
`HookInstallerMutationTest::install_writes_where_the_hooks_already_are` and
`::clean_removes_the_hook_scripts_and_nothing_else` (every row of the first table, in both
directories), `HookStatusInspectorTest::it_compares_core_hooks_path_with_the_directory_in_use`,
`tests/System/Commands/HooksDirectoryCommandsTest.php` (the commands).

