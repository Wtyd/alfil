# Factor table — the examples of the pages about hooks

The tests read each example from its page and run it as it is, so they fail when the page falls behind
the code and when the code falls behind the page. An example is the first code block after a text that
the page has only once; the name of the row, or the message of the failure, is the page and that text.

```
INVARIANTE(S):
  I1. An example does what the page says of it, copied as it is.
  I2. An example that names a flow, a job, a key or an option that does not exist fails.
```

## What takes the binary, a shell and git — `DocExamplesReleaseTest`

| Example | Factors | Result |
|---|---|---|
| `how-to/ai-hooks.md`, the seven stop hooks | first stop · the next one, with the loop guard of the agent · the first one with the flow passing | the answer of that agent · nothing, or the same answer in the hook without `--hook-input` · nothing; exit 0 and an empty stderr every time |
| `how-to/ai-hooks.md`, the hooks of Claude Code, Codex CLI and Gemini CLI | the agent is in a subdirectory of a project whose path has a space | the same answer as from the root |
| `how-to/ai-hooks.md`, the hook before a tool | the flow fails · passes | `deny` · nothing |
| `how-to/ai-hooks.md`, the hook after an edit | the file is in the `paths` of the job, and another one there is broken too · is outside · is not on disk | only that file is reported · nothing · nothing |

How an agent runs its hook comes from the example: `bash`, with bash; `command`, with `sh -c`.

Not here: the hooks of Copilot CLI and Cursor from a subdirectory, because Cursor runs them from the root
and Copilot does not say; and `alfil flows pre-commit`, which does not do what `how-to/ai-hooks.md` says yet.
