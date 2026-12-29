# Factor table — the examples of the pages about hooks

The tests read each example from its page and run it as it is, so they fail when the page falls behind
the code and when the code falls behind the page. An example is the first code block after a text that
the page has only once; the name of the row, or the message of the failure, is the page and that text.

```
INVARIANTE(S):
  I1. An example does what the page says of it, copied as it is.
  I2. An example that names a flow, a job, a key or an option that does not exist fails.
```

## Fragments of configuration — `HookExamplesTest`

In process, with a double for the branch and the staged files. The provider is the table: event ×
branch × staged file. Each condition of an example has a row where it holds and one where it does not.
The exception is the `exclude-files` of `phpcs` in Conditional execution: `src/*` does not enter
`src/Generated/`, so there is nothing left for it to exclude.

| Example | Conditions it crosses |
|---|---|
| `configuration/hooks.md`, Basic syntax | event; two refs in order |
| `configuration/hooks.md`, Conditional execution | `only-on` (each branch · another) × `exclude-on` (each pattern · another) × `only-files` (`*.php`, `src/**`, `src/*` · another) |
| `configuration/hooks.md`, Combining conditions | `only-on` × `only-files` · `exclude-on` × `exclude-files` · `only-on` × `exclude-on` |
| `configuration/hooks.md`, Hook ref execution mode | `fast` · `fast-branch` |
| `how-to/conditional-hooks.md`, its five examples | one condition alone (three examples), two that must both hold, one that excludes what the other includes |
| `tools/commit-msg.md`, Quick start, Preset + override, Rules only | a message that keeps the rules · one for each rule the example writes or keeps |

## What takes the binary, a shell and git — `DocExamplesReleaseTest`

| Example | Factors | Result |
|---|---|---|
| `how-to/ai-hooks.md`, the seven stop hooks | first stop · the next one, with the loop guard of the agent · the first one with the flow passing | the answer of that agent · nothing, or the same answer in the hook without `--hook-input` · nothing; exit 0 and an empty stderr every time |
| `how-to/ai-hooks.md`, the hooks of Claude Code, Codex CLI and Gemini CLI | the agent is in a subdirectory of a project whose path has a space | the same answer as from the root |
| `how-to/ai-hooks.md`, the hook before a tool | the flow fails · passes | `deny` · nothing |
| `how-to/ai-hooks.md`, the hook after an edit | the file is in the `paths` of the job, and another one there is broken too · is outside · is not on disk | only that file is reported · nothing · nothing |
| `tools/commit-msg.md`, Quick start | the commit shown as rejected · the one that passes | no commit, and what the page says it prints · the commit |
| `tools/commit-msg.md`, Manual invocation | `--message` · `--message-file` · `--format=json` | every line exits 0 |
| `configuration/hooks.md`, Custom hook command | — | the script, byte for byte |
| `migration/to-4-1.md`, from top to bottom | a project of 4.0 with its hooks committed, a local override and a run in its history | hooks, configuration, override and history are in `.alfil/`, a commit fires the hook, nothing is reported as deprecated; `cli/hook.md` gives the same commands |

How an agent runs its hook comes from the example: `bash`, with bash; `command`, with `sh -c`.

Not here: the hooks of Copilot CLI and Cursor from a subdirectory, because Cursor runs them from the root
and Copilot does not say; `alfil flows pre-commit`, which does not do what `how-to/ai-hooks.md` says yet;
and the configurations of the home page and of the migration guides, which are in `DocConfigTest`.
