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

Claude Code is the default. For another agent, [`--agent`](#choose-the-agent-agent) makes Alfil
answer in that agent's protocol and read its hook event the way it writes it.

## The `--format=agent-hook` contract

| Outcome | stdout | Exit code |
|---|---|---|
| All jobs pass | *(empty)* | `0` |
| One or more jobs fail | `{"decision":"block","reason":"## job\n<output>…"}`, or the [answer of the agent](#choose-the-agent-agent) | `0` |
| Configuration / invocation error | error message on **stderr** | `1` |
| Stopped by a signal (the agent's own hook timeout, Ctrl-C) | the block for the jobs it cut short | `128` + signal |

!!! important "Why a failing run still exits `0`"
    Exit `0` is the one code every agent reads the JSON on. Claude Code also honours valid JSON
    with another code, but exit `2` blocks with stderr as the only reason, and GitHub Copilot CLI
    **denies** the tool call on any non-zero exit of a `preToolUse` hook. So
    `--format=agent-hook` always exits 0 on a lint failure and signals the block through stdout
    instead. A genuine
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
            "command": "cd \"$CLAUDE_PROJECT_DIR\" && vendor/bin/alfil flow qa --fast-dirty --format=agent-hook"
          }
        ]
      }
    ]
  }
}
```

Claude Code runs a hook in the directory the agent is in, and that changes when it runs `cd`. So
the command goes first to the root of the project, where `alfil.php` and the `paths` of the jobs
are. `$CLAUDE_PROJECT_DIR` is the directory the session started in, also after the agent enters a
git worktree: to check the worktree, write `$(git rev-parse --show-toplevel)` instead.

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
| OpenAI Codex CLI | `Stop` | `.codex/hooks.json` | 0.180.0 (December 2026) |

All of them send the hook event as JSON on stdin, with `stop_hook_active: true` when the agent is
already continuing because of a stop hook. The rest of this section is written for Claude
Code ([hooks reference](https://code.claude.com/docs/en/hooks)); what differs in Copilot CLI
is under [GitHub Copilot CLI](#github-copilot-cli), and the Codex configuration under
[Other agents](#configure-each-agent).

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
            "command": "cd \"$CLAUDE_PROJECT_DIR\" && vendor/bin/alfil flow qa --fast-dirty --format=agent-hook --hook-input"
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
(`grep -q '"stop_hook_active": *true' && exit 0; …`). It still works on its own, and it is why the next
section matters. Do not keep it next to `--hook-input`: `grep` consumes the event, Alfil finds
stdin empty and exits `1`, and the hook never blocks. Remove the guard when you add the option.

### Claude Code runs hook commands under `sh -c`

On Linux and macOS, Claude Code passes the `command` string to `sh -c`, not to your login
shell. On Debian and Ubuntu, `sh` is `dash`, which does not understand bash syntax.

!!! warning "Do not redirect the command, and mind the shell"
    With `--format=agent-hook` there is nothing to silence: stdout carries only the
    protocol (empty, or the `block` JSON), and stderr only what is wrong with the
    configuration: its warnings, or the error that stops the run (exit `1`). Any redirection of stdout swallows the JSON, and the hook
    never blocks again.

    If the hook line runs other commands before Alfil and silences them, remember it runs
    under `dash`: `cmd &>/dev/null` is not a redirection there but "run `cmd` in the
    background", so its output lands on stdout next to the JSON and Claude Code can no longer
    parse it. The hook then never blocks, and nothing reports it. Write `cmd >/dev/null 2>&1`
    (POSIX), or set `"shell": "bash"` on the hook.

Claude Code can also run a command without a shell, with its arguments in `args`. Do not use it for
Alfil: without a shell there is no `cd`, and the hook stops working as soon as the agent moves to a
subdirectory.

### GitHub Copilot CLI

Copilot CLI reads hooks from `.github/hooks/*.json` and fires `agentStop` when the agent
ends its turn. It accepts the same stdout protocol — `{"decision":"block","reason":…}` forces
another turn with the `reason` as the next instruction, and an empty output lets the agent
stop — so the same run works, guard included:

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

`--agent=copilot --hook-input` reads that `stop_hook_active` itself, so the shell guard can go;
that line is in [Configure each agent](#configure-each-agent), and it has not been run with
Copilot CLI yet.

## Works with `flow`, `flows` and `job`

`--format=agent-hook` is available on all three execution commands, so you can scope
the stop hook to a single fast job instead of the whole flow:

```bash
# Whole QA flow over the working tree
alfil flow qa --fast-dirty --format=agent-hook

# A single fast job
alfil job phpstan_src --fast-dirty --format=agent-hook

# A meta-flow of several flows
alfil flows checks --fast-dirty --format=agent-hook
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
            "command": "cd \"$CLAUDE_PROJECT_DIR\" && vendor/bin/alfil flow qa --fast-dirty --format=agent-hook --hook-event=pre-tool-use"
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

!!! warning "The shapes above are Claude Code's"
    Other agents expect another answer around a tool call: GitHub Copilot CLI wants
    `permissionDecision` at the top level of the JSON, Gemini CLI a `decision`, Cursor a
    `permission`. Answered in Claude Code's shape, their hook would not stop the tool, and
    nothing would report it. Add [`--agent`](#choose-the-agent-agent) to the hook command.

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
            "command": "cd \"$CLAUDE_PROJECT_DIR\" && vendor/bin/alfil job phpcs_src --format=agent-hook --hook-input"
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
`--hook-event` is the event whatever `hook_event_name` says. `--exclude-pattern` needs `--files` or
`--files-from`: it does not filter the file of the event.

The fields are read strictly: `stop_hook_active` counts only as the boolean `true`, and a
`file_path` that is not a non-empty string is treated as absent. An empty stdin, or one that is
not a JSON object, is an invocation error (stderr, exit `1`, no job runs), and so is
`--hook-input` with a format other than `agent-hook`. The stop hook and the edited-file hook
above were run with Claude Code 2.1.334.

The field names are Claude Code's. With [`--agent`](#choose-the-agent-agent), `--hook-input`
reads the fields of that agent instead, and only those: the
[comparison table](#what-is-common-and-what-is-not) lists them.

## Choose the agent: `--agent`

Every agent runs hooks, and no two of them speak quite the same protocol. `--agent` tells Alfil
which one runs the hook, and that agent's protocol governs both sides of it: the answer Alfil
prints, and where `--hook-input` looks for the event, the edited files and the loop guard.

| `--agent` | Agent |
|---|---|
| `claude` (default) | Claude Code |
| `copilot` | GitHub Copilot CLI |
| `codex` | OpenAI Codex CLI |
| `gemini` | Gemini CLI |
| `cursor` | Cursor, Agents Window (`.cursor/hooks.json`) |

Without the option, or with `--agent=claude`, every byte is what Alfil printed before the option
existed. The option belongs to `--format=agent-hook`: a value that is not in the table, or the
option with another format, is an invocation error (stderr, exit `1`, no job runs). There is
deliberately **no** detection from the environment: the agent is always written in the hook
command.

!!! warning "Built from each agent's reference"
    Claude Code and OpenAI Codex CLI have been run with every event, and GitHub Copilot CLI with
    `agentStop`. The other answers and fields come from each agent's hooks reference and source
    code, read in December 2026: they have not been run against the agent yet. Agents change their
    hooks between releases; if one of them ignores Alfil's answer, please open an issue with its
    version.

### What Alfil answers

The `reason` is the same text for every agent: one `## <job>` section per failed job. Only the
envelope changes. A passing run prints nothing, and the exit code is `0` either way.

| `--agent` | Stop | Before a tool (`pre-tool-use`) | After a tool (`post-tool-use`) |
|---|---|---|---|
| `claude` | `{"decision":"block","reason"}` | `{"hookSpecificOutput":{"hookEventName":"PreToolUse","permissionDecision":"deny","permissionDecisionReason"}}` | `{"decision":"block","reason"}` |
| `copilot` | `{"decision":"block","reason"}` | `{"permissionDecision":"deny","permissionDecisionReason"}` | `{"additionalContext"}` |
| `codex` | `{"decision":"block","reason"}` | as `claude` | `{"hookSpecificOutput":{"hookEventName":"PostToolUse","additionalContext"}}` |
| `gemini` | `{"decision":"deny","reason"}` | `{"decision":"deny","reason"}` | `{"hookSpecificOutput":{"additionalContext"}}` |
| `cursor` | `{"followup_message"}` | `{"permission":"deny","user_message","agent_message"}` | `{"additional_context"}` |

After a tool, Codex CLI and Gemini CLI would **replace** the result of the tool with a blocking
`decision`, and the agent would believe its edit failed. They get the context field instead,
which keeps the result and puts the reason next to it. Cursor's `user_message` is a fixed line
for you (`Alfil: the QA checks failed; the agent has the details.`); the jobs' output goes to the
agent in `agent_message`.

### What is common and what is not

The same hook, agent by agent. **Bold** marks what one agent does its own way.

| | Claude Code | Copilot CLI | Codex CLI | Gemini CLI | Cursor |
|---|---|---|---|---|---|
| Hook configuration | `.claude/settings.json` | `.github/hooks/*.json` | `.codex/hooks.json` | `.gemini/settings.json` | `.cursor/hooks.json` |
| Stop event | `Stop` | `agentStop` or `Stop` | `Stop` | **`AfterAgent`** | `stop` |
| Event before a tool | `PreToolUse` | `preToolUse` or `PreToolUse` | `PreToolUse` | **`BeforeTool`** | `preToolUse` |
| Event after a tool | `PostToolUse` | `postToolUse` or `PostToolUse` | `PostToolUse` | **`AfterTool`** | `postToolUse` |
| Event name on stdin (`hook_event_name`) | yes | **only with the PascalCase names** | yes | yes | yes, value not documented |
| Loop guard on stdin | `stop_hook_active` | `stop_hook_active` | `stop_hook_active` | `stop_hook_active` | **`loop_count` > 0** |
| Consecutive stop blocks before the agent gives up | 8 | 8 | none documented | none of its own | **5 (`loop_limit`)** |
| Where the edited file is | `tool_input.file_path` | **`toolArgs.path`**, `tool_input.file_path` | **the lines of the patch in `tool_input.command`** | `tool_input.file_path` | **`file_path`**, `tool_input.file_path` |
| Files per tool call | one | one | **several** | one | one |
| Default timeout | 600 s | **30 s** | 600 s | 60 s | not documented |
| Unit of the timeout | seconds | seconds (`timeoutSec`) | seconds | **milliseconds** | seconds |
| Non-zero exit of a hook before a tool | goes on | **denies the tool** | goes on | goes on | goes on |
| Run without a shell (`args`) | yes | yes (`exec`) | not documented | not documented | not documented |
| Run with Alfil | every event | `agentStop` | every event (0.180.0) | not yet | not yet |

What every agent shares: the event arrives as JSON on stdin, the answer is one JSON object on
stdout, exit `0` is the code they all read it on, and an empty stdout lets the agent go on.

Cursor does not document the value of `hook_event_name`; Alfil takes it to be the name of the
event in the configuration (`stop`, `preToolUse`, `postToolUse`), and `--hook-event` settles it
if it is not.

`--hook-input` reads only the fields of the agent in `--agent`. A `stop_hook_active` in Cursor's
event, or a `loop_count` in another agent's, is not a loop guard, and the run goes ahead. The
paths of a Codex patch are the files added, updated or moved to; a deleted file is not checked.

### Configure each agent

The commands below are a starting point for each agent, written from its reference. `--fast-dirty`
and `--hook-input` work the same in all of them.

**GitHub Copilot CLI** — `.github/hooks/alfil.json`. Copilot gives a hook 30 seconds by default;
raise `timeoutSec` above what your flow takes, or a slow run never blocks.

```json
{
  "version": 1,
  "hooks": {
    "agentStop": [
      {
        "type": "command",
        "bash": "vendor/bin/alfil flow qa --fast-dirty --format=agent-hook --agent=copilot --hook-input",
        "timeoutSec": 300
      }
    ]
  }
}
```

With the camelCase names (`agentStop`, `preToolUse`, `postToolUse`) Copilot does not put the name
of the event on stdin. On a `preToolUse` or `postToolUse` hook written that way, pass
`--hook-event` too; with the PascalCase names (`PreToolUse`) `--hook-input` finds it. Keep the
hook before a tool short: Copilot denies the tool call on any non-zero exit, and that includes
the exit `1` of a broken `alfil.php`.

**OpenAI Codex CLI** — `.codex/hooks.json`. Codex skips a new or changed hook until you approve it
in `/hooks`, and it may run the hook from a subdirectory, so the command goes first to the root of
the repository, where `alfil.php` and the `paths` of the jobs are.

```json
{
  "hooks": {
    "Stop": [
      {
        "hooks": [
          {
            "type": "command",
            "command": "cd \"$(git rev-parse --show-toplevel)\" && vendor/bin/alfil flow qa --fast-dirty --format=agent-hook --agent=codex --hook-input",
            "timeout": 300
          }
        ]
      }
    ]
  }
}
```

Codex edits files with patches: a `PostToolUse` hook on `apply_patch` checks every file the patch
adds, updates or moves.

**Gemini CLI** — `.gemini/settings.json`. The timeout is in **milliseconds**.

```json
{
  "hooks": {
    "AfterAgent": [
      {
        "hooks": [
          {
            "name": "alfil",
            "type": "command",
            "command": "cd \"$GEMINI_PROJECT_DIR\" && vendor/bin/alfil flow qa --fast-dirty --format=agent-hook --agent=gemini --hook-input",
            "timeout": 300000
          }
        ]
      }
    ]
  }
}
```

Gemini CLI now serves Gemini Code Assist Standard and Enterprise licences; free and Google AI
Pro/Ultra accounts moved to Antigravity CLI, whose hooks follow another protocol that Alfil does
not speak.

**Cursor** — `.cursor/hooks.json`, read by the Agents Window. Cursor stops asking after
`loop_limit` follow-ups; `--hook-input` reads its `loop_count` and lets the agent stop after the
first.

```json
{
  "version": 1,
  "hooks": {
    "stop": [
      {
        "command": "vendor/bin/alfil flow qa --fast-dirty --format=agent-hook --agent=cursor --hook-input",
        "timeout": 300
      }
    ]
  }
}
```

!!! warning "Cursor also runs the hooks of `.claude/settings.json`"
    Cursor loads Claude Code's hooks by default and understands Claude Code's answer, but it
    puts **no cap** on how many times such a stop hook may block, and it does not say whether it
    sends `stop_hook_active`. A Claude Code stop hook without a working loop guard could keep the
    agent going indefinitely. In a project shared by both agents, give Cursor its own
    `.cursor/hooks.json`.

The Cursor brand is now Grok Build, and its documentation lives at `docs.grok.com`. Its terminal
UI (`grok`) reads the same file but ignores the answer of the `stop` hook.

## See also

- [Output Formats](output-formats.md) — the full `--format` reference.
- [Execution modes](../execution-modes.md#fast-dirty-mode-fast-dirty) — what `--fast-dirty` analyses.
