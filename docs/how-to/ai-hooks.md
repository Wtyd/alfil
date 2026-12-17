# AI Agent Hooks

AI coding agents such as **Claude Code** and **GitHub Copilot CLI** can run a *stop hook* — a command executed
when the agent finishes a turn. If the command blocks, the agent is told *why* and
keeps working instead of handing back unfinished, failing code.

Alfil closes this loop natively:

- **Input side** — [`--fast-dirty`](../execution-modes.md#fast-dirty-mode-fast-dirty)
  analyses the unified working tree (modified + untracked files), exactly the set an
  agent touches without staging.
- **Output side** — `--format=agent-hook` emits the stop-hook protocol those agents read
  directly, so no wrapper script is needed.

## The `--format=agent-hook` contract

| Outcome | stdout | Exit code |
|---|---|---|
| All jobs pass | *(empty)* | `0` |
| One or more jobs fail | `{"decision":"block","reason":"## job\n<output>…"}` | `0` |
| Configuration / invocation error | error message on **stderr** | `1` |
| Stopped by a signal (the agent's own hook timeout, Ctrl-C) | the block for the jobs it cut short | `128` + signal |

!!! important "Why a failing run still exits `0`"
    The stop-hook protocol only honours the `{"decision":"block"}` JSON
    when the process **exits 0**. A non-zero exit makes Claude Code surface stderr and
    treat it as a native, unexplained block. So `--format=agent-hook` always exits 0
    on a lint failure and signals the block through stdout instead. A genuine
    *configuration* error (bad `alfil.php`, undefined flow) still exits `1` — that
    is a tooling problem for you to fix, not a reason to block the agent.

The `reason` aggregates the plain-text output of **every** failed job under a Markdown
`## <jobName>` heading, `\n\n`-separated. ANSI colours are stripped and the payload is a
single valid JSON line, so the agent receives clean, readable feedback. A job that did not fail
by what it printed says so in its section: `Job time threshold exceeded: took 2.0s, fail-after 1s`
when its own [`fail-after`](../configuration/jobs.md#per-job-time-threshold-warn-after-fail-after)
flipped it, the equivalent line for a memory threshold, or `No output (exit code 1)` when the
tool failed in silence.

!!! note "`claude-code` is the same format"
    The format shipped as `--format=claude-code`, named after the first agent it was written
    for. That name stays: both spellings produce the same output and exit code, there is no
    deprecation, and a hook command that already uses `claude-code` needs no change.

## Configure the Claude Code stop hook

Add a single command to your `~/.claude/settings.json` (or the project-level
`.claude/settings.json`):

```json
{
  "hooks": {
    "Stop": [
      {
        "hooks": [
          {
            "type": "command",
            "command": "vendor/bin/alfil flow qa --fast-dirty --format=agent-hook"
          }
        ]
      }
    ]
  }
}
```

When the agent stops:

- **Working tree is clean of QA issues** → the command prints nothing and exits 0.
  Claude Code ends the turn normally.
- **A tool reports problems** → the command prints the `block` JSON. Claude Code reads
  the `reason`, keeps the turn open, and the agent fixes the reported issues.

!!! tip "Before vs after"
    Previously this required a per-repo bash wrapper that captured stdout + exit code
    and re-emitted the JSON. With `--format=agent-hook` that wrapper disappears — the
    `settings.json` command is the whole integration.

## The agent's side of the hook

!!! note "This section is about the agents, not Alfil"
    Nothing below changes what `--format=agent-hook` prints. It describes how each agent
    runs a stop hook — its loop protection, the shell it uses, where its configuration
    lives — and how to write the hook command so that it works with that behaviour. These
    details come from each agent's own reference and may change with its releases; Alfil does
    not control them.

Alfil has been run as a real stop hook with these agents:

| Agent | Stop event | Hook configuration | Tested with |
|---|---|---|---|
| Claude Code | `Stop` | `.claude/settings.json` | 2.1.334 (December 2026) |
| GitHub Copilot CLI | `agentStop` | `.github/hooks/*.json` | 1.0.95 (October 2026) |

Both send the hook event as JSON on stdin, with `stop_hook_active: true` when the agent is
already continuing because of a stop hook. The rest of this section is written for Claude
Code ([hooks reference](https://code.claude.com/docs/en/hooks)); what differs in Copilot CLI
is under [GitHub Copilot CLI](#github-copilot-cli).

### Avoid blocking forever

The command above blocks on **every** attempt to stop while the problem is still there. When
the agent cannot fix it (a pre-existing error, a tool that is not installed), each stop is
blocked again, and Claude Code only ends the turn after **8 consecutive continuations**. The
counter resets each time Claude calls a tool, and `CLAUDE_CODE_STOP_HOOK_BLOCK_CAP` raises it.

Claude Code sends the hook event as JSON on stdin, and for the Stop event it includes
`stop_hook_active: true` when the agent is already continuing because of a stop hook.
`--hook-input` makes Alfil read that event, so it blocks once and then lets the agent stop:

```json
{
  "hooks": {
    "Stop": [
      {
        "hooks": [
          {
            "type": "command",
            "command": "vendor/bin/alfil",
            "args": ["flow", "qa", "--fast-dirty", "--format=agent-hook", "--hook-input"]
          }
        ]
      }
    ]
  }
}
```

The first stop runs the flow and, if a job fails, blocks with its output. The next consecutive
stop arrives with `stop_hook_active: true`: Alfil prints nothing, runs nothing and exits `0`, so
the turn ends — **whether or not the agent fixed everything**. The agent gets one
round of fixes per turn; whatever is left is for you to see, and the git `pre-commit` hook still
stops it from being committed. Leave `--hook-input` out if you prefer the agent to keep working
until the flow passes, and accept that a problem it cannot fix will cost it up to 8 rounds.

Before `--hook-input` existed the same guard was a line of shell in front of the command
(`grep -q '"stop_hook_active": *true' && exit 0; …`). It still works, and it is why the next
section matters.

### Claude Code runs hook commands under `sh -c`

On Linux and macOS, Claude Code passes the `command` string to `sh -c`, not to your login
shell. On Debian and Ubuntu, `sh` is `dash`, which does not understand bash syntax.

!!! warning "Do not redirect the command, and mind the shell"
    With `--format=agent-hook` there is nothing to silence: stdout carries only the
    protocol (empty, or the `block` JSON) and stderr stays empty unless the configuration
    itself is broken (exit `1`). Any redirection of stdout swallows the JSON, and the hook
    never blocks again.

    If the hook line runs other commands before Alfil and silences them, remember it runs
    under `dash`: `cmd &>/dev/null` is not a redirection there but "run `cmd` in the
    background", so its output lands on stdout next to the JSON and Claude Code can no longer
    parse it. The hook then never blocks, and nothing reports it. Write `cmd >/dev/null 2>&1`
    (POSIX), or set `"shell": "bash"` on the hook.

When the hook needs no shell at all, declare the arguments in `args`. Claude Code then runs
the command directly, without a shell:

```json
{
  "type": "command",
  "command": "vendor/bin/alfil",
  "args": ["flow", "qa", "--fast-dirty", "--format=agent-hook"]
}
```

### GitHub Copilot CLI

Copilot CLI reads hooks from `.github/hooks/*.json` and fires `agentStop` when the agent
ends its turn. It accepts the same stdout protocol — `{"decision":"block","reason":…}` forces
another turn with the `reason` as the next instruction, and an empty output lets the agent
stop — so the command is the same one as above, guard included:

```json
{
  "version": 1,
  "hooks": {
    "agentStop": [
      {
        "type": "command",
        "bash": "grep -q '\"stop_hook_active\": *true' && exit 0; vendor/bin/alfil flow qa --fast-dirty --format=agent-hook",
        "timeoutSec": 60
      }
    ]
  }
}
```

Two details from the run with Copilot CLI 1.0.95: the event JSON on stdin
uses camelCase names (`sessionId`, `stopReason`, …) **except** `stop_hook_active`, which keeps
its snake_case name, so the guard works unchanged; and the
[Copilot hooks reference](https://docs.github.com/en/copilot/reference/hooks-reference) documents
the same limit of 8 consecutive blocks.

## Works with `flow`, `flows` and `job`

`--format=agent-hook` is available on all three execution commands, so you can scope
the stop hook to a single fast job instead of the whole flow:

```bash
# Whole QA flow over the working tree
alfil flow qa --fast-dirty --format=agent-hook

# A single fast job
alfil job phpstan_src --fast-dirty --format=agent-hook

# A meta-flow of several flows
alfil flows pre-commit --fast-dirty --format=agent-hook
```

## Run around a tool call: PreToolUse and PostToolUse

A stop hook reviews the work once, when the turn ends. Claude Code can also run a hook around
each tool call — before it, to prevent it, or after it, to comment on what it did.
`--hook-event` makes `--format=agent-hook` answer in the shape that event expects:

| `--hook-event` | Claude Code event | stdout when a job fails |
|---|---|---|
| `stop` (default) | `Stop` | `{"decision":"block","reason":"…"}` |
| `post-tool-use` | `PostToolUse` | `{"decision":"block","reason":"…"}` |
| `pre-tool-use` | `PreToolUse` | `{"hookSpecificOutput":{"hookEventName":"PreToolUse","permissionDecision":"deny","permissionDecisionReason":"…"}}` |

Only the envelope changes. The reason is the same text under every event, a passing run prints
nothing, and the exit code is `0` either way.

A PreToolUse hook that runs the flow before every Bash command of the agent:

```json
{
  "hooks": {
    "PreToolUse": [
      {
        "matcher": "Bash",
        "hooks": [
          {
            "type": "command",
            "command": "vendor/bin/alfil",
            "args": ["flow", "qa", "--fast-dirty", "--format=agent-hook", "--hook-event=pre-tool-use"]
          }
        ]
      }
    ]
  }
}
```

When a job fails, the command is **not** run and the agent reads the reason instead. The same
entry under `"PostToolUse"`, with `--hook-event=post-tool-use`, runs the flow after the tool: the
tool has already run, and the agent receives the reason next to its result. Both were tested
with Claude Code 2.1.334. A hook like this runs on every matching tool call, so point it at a
fast flow or a single job.

!!! warning "Claude Code only"
    Hooks around a tool call work with Claude Code only. GitHub Copilot CLI has its own
    `preToolUse` and `postToolUse` events, but its
    [hooks reference](https://docs.github.com/en/copilot/reference/hooks-reference) expects a
    different answer: `permissionDecision` at the top level of the JSON, not inside
    `hookSpecificOutput`, and `additionalContext` after the tool, while it reads
    `decision`/`reason` only on `agentStop` and `subagentStop`. Going by that reference, an Alfil
    hook on those events would not stop the tool, and nothing would report it. With Copilot CLI, use the
    [`agentStop` hook](#github-copilot-cli).

!!! note "A PreToolUse hook without `--hook-event`"
    Claude Code still accepts the Stop shape on PreToolUse — it maps the deprecated top-level
    `"decision": "block"` to `"deny"` — so a PreToolUse hook written without the option blocks
    too. Pass `--hook-event=pre-tool-use` anyway: it is the shape the
    [hooks reference](https://code.claude.com/docs/en/hooks) documents for that event.

`--hook-event` belongs to `--format=agent-hook`. A value that is not one of the three events, or
the option together with any other format, is an invocation error: a message on stderr, exit
`1`, and no job is run.

### Check only the file that was edited

An Edit or Write event names the file it touched. With `--hook-input` that file becomes the
input of the run, as if it had been passed with `--files`, and the event tells Alfil which
shape to answer in — no `--hook-event` needed:

```json
{
  "hooks": {
    "PostToolUse": [
      {
        "matcher": "Edit|Write",
        "hooks": [
          {
            "type": "command",
            "command": "vendor/bin/alfil",
            "args": ["job", "phpcs_src", "--format=agent-hook", "--hook-input"]
          }
        ]
      }
    ]
  }
}
```

After each edit the job runs on that one file. When the file is outside the job's `paths` the
job is skipped and the hook says nothing; the same happens when the file is not on disk, which
is the case of a PreToolUse hook on a `Write` that creates it. As with `--files`, only
[accelerable](../execution-modes.md#which-jobs-are-accelerable) jobs narrow down to the file — any other job in a flow runs
in full — so a single job, or a flow of accelerable ones, is what belongs in this hook.

## What `--hook-input` reads

`--hook-input` reads the hook event the agent writes to stdin, and only with the option is
stdin read at all. Three fields have an effect:

| Field of the event | Effect |
|---|---|
| `stop_hook_active: true` | Nothing runs and nothing is printed; exit `0`. |
| `tool_input.file_path` | The run checks that file, as `--files=<path>` would. The path is resolved first (symlinks and `..`), so it does not matter how the agent reaches the project. A path that is not a file on disk leaves nothing to run: no output, exit `0`. |
| `hook_event_name` | `PreToolUse` and `PostToolUse` select the payload of `--hook-event=pre-tool-use` and `post-tool-use`. Any other event is answered as `stop`. |

What you type wins over what the agent sends: `--files`, `--files-from` or a `--fast*` mode on
the command line is the set that runs and the file of the event is ignored, and an explicit
`--hook-event` is the event whatever `hook_event_name` says.

The fields are read strictly: `stop_hook_active` counts only as the boolean `true`, and a
`file_path` that is not a non-empty string is treated as absent. An empty stdin, or one that is
not a JSON object, is an invocation error (stderr, exit `1`, no job runs), and so is
`--hook-input` with a format other than `agent-hook`. The stop hook and the edited-file hook
above were run with Claude Code 2.1.334.

The field names are Claude Code's. Copilot CLI writes its events with camelCase names, except
`stop_hook_active`, so on an `agentStop` hook only the loop guard could apply. `--hook-input` has
not been tested with Copilot CLI: the [Copilot example](#github-copilot-cli) keeps the shell
guard.

## Other agents

What works with each agent:

| | Claude Code | GitHub Copilot CLI |
|---|---|---|
| Stop hook (`--format=agent-hook`) | yes | yes (`agentStop`) |
| Around a tool call (`--hook-event`) | yes | no: its reference expects another answer |
| Reading the event (`--hook-input`) | yes | not tested |

OpenAI Codex CLI (`Stop`) and Gemini CLI (`AfterAgent`) document the same JSON shape for the
stop hook, but Alfil has not been tested with them. Cursor's `stop` hook uses a different field
(`followup_message`) and is not supported. There is deliberately **no** auto-detection from
environment variables: the format you want is always explicit.

## See also

- [Output Formats](output-formats.md) — the full `--format` reference.
- [Execution modes](../execution-modes.md#fast-dirty-mode-fast-dirty) — what `--fast-dirty` analyses.
