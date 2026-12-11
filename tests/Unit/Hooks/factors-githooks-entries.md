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
