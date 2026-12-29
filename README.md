

<p align="center">
    <a href="https://github.com/Wtyd/alfil/commits/" title="Last Commit"><img src="https://img.shields.io/github/last-commit/Wtyd/alfil"></a>
    <a href="https://github.com/Wtyd/alfil/issues" title="Open Issues"><img src="https://img.shields.io/github/issues/Wtyd/alfil"></a>
    <a href="https://github.com/Wtyd/alfil/blob/master/LICENSE" title="License"><img src="https://img.shields.io/github/license/Wtyd/alfil"></a>
    <a href="#2-requirements" title="PHP Versions Supported"><img alt="PHP Versions Supported" src="https://img.shields.io/badge/php-7.4%20to%208.5-777bb3.svg?logo=php&logoColor=white&labelColor=555555"></a> 
    <img src="https://img.shields.io/github/v/release/Wtyd/alfil">
</p>
<p align="center">
  <a href="https://github.com/Wtyd/alfil/actions/workflows/ci.yml" title="Build"><img src="https://github.com/Wtyd/alfil/actions/workflows/ci.yml/badge.svg"></a>
  <a href="https://github.com/Wtyd/alfil/actions/workflows/schedule-ci.yml" title="Build"><img src="https://github.com/Wtyd/alfil/actions/workflows/schedule-ci.yml/badge.svg"></a>
</p>

# 1. Wtyd/Alfil

Alfil (GitHooks until 3.x) is a standalone CLI tool (.phar) for managing git hooks and running QA tools in PHP projects. Built with Laravel Zero. Already on 4.0? 4.1 gathers the configuration, the hooks and the run history in `.alfil/`: see [Upgrading to 4.1](https://wtyd.github.io/alfil/migration/to-4-1/).

> **Formerly GitHooks.** Up to 3.x this project was published as `wtyd/githooks`, with the binary `vendor/bin/githooks`. From 4.0 it is `wtyd/alfil`: the same tool and the same repository, renamed. `wtyd/githooks` is marked as abandoned on Packagist in favour of `wtyd/alfil`, and its last release is 3.8.1. A `githooks.php` configuration is still read until 5.0. To switch, replace the package and regenerate the hooks:
>
> ```bash
> composer remove --dev wtyd/githooks
> composer require --dev wtyd/alfil
> vendor/bin/alfil hook
> ```
>
> The rest of the changes are in [Upgrading from 3.x to 4.0](https://wtyd.github.io/alfil/migration/to-4-0/).

**Why Alfil?**
* **Standalone binary** — distributed as `.phar`, so its dependencies don't interfere with your project.
* **Managed with Composer** — no need for Phive or other tools.
* **Unified configuration** — one file (`alfil.php`) configures all QA tools, hooks, and execution options.
* **Hooks, flows, jobs** — map git events to groups of QA tasks with parallel execution, fail-fast, and conditional execution.
* **Language agnostic** — the `custom` job type can run any command (`eslint`, `prettier`, `composer audit`, etc.), so Alfil manages both backend and frontend QA from a single configuration.

# 2. Requirements
* PHP >= 7.4
* The QA tools you want to run (phpstan, phpcs, phpmd, etc.)

# 3. Install

#### 1. Install Alfil as a dev dependency:
```bash
composer require --dev wtyd/alfil
```

**Note:** for PHP < 8.1 you must add the following events to the `scripts` section in your `composer.json`:

```json
"scripts": {
    "post-update-cmd": "Wtyd\\Alfil\\Utils\\ComposerUpdater::phpOldVersions",
    "post-install-cmd": "Wtyd\\Alfil\\Utils\\ComposerUpdater::phpOldVersions"
}
```
Then run `composer update wtyd/alfil`.

#### 2. Initialize the configuration file:
```bash
alfil conf:init
```

In interactive mode, Alfil detects QA tools in `vendor/bin/` and generates a tailored `.alfil/alfil.php`. You can also use `--no-interaction` to copy a template. An `alfil.php` in the project root or in `qa/` is read too: put the file where it suits the project.

#### 3. Install the git hooks:
```bash
alfil hook
```

This creates a `.alfil/hooks/` directory with universal hook scripts and configures `git config core.hooksPath .alfil/hooks`. The `.alfil/hooks/` directory should be committed to version control.

Hooks installed before 4.1 live in `.githooks/` and keep working there until 5.0; `alfil hook` never moves them by itself. Moving them is `alfil hook:clean`, `alfil hook` and a commit: see [Upgrading to 4.1](https://wtyd.github.io/alfil/migration/to-4-1/).

To install the hooks in every clone, add this to your `composer.json`. It does nothing in CI, where nobody commits, nor in `composer install --no-dev`, where Alfil is not installed:

```json
"scripts": {
    "git-hooks": "@php -r \"getenv('CI') || getenv('COMPOSER_DEV_MODE') === '0' || passthru('php vendor/bin/alfil hook');\"",
    "post-update-cmd": "@git-hooks",
    "post-install-cmd": "@git-hooks"
}
```

# 4. Usage

When you commit, all configured QA tools run automatically. If all checks pass, the commit proceeds. If not, you fix the code and try again.

**All checks passed:**
```
  parallel_lint - OK. Time: 150ms
  phpcs_src - OK. Time: 890ms
  phpstan_src - OK. Time: 2.34s
  phpmd_src - OK. Time: 1.23s

Results: 4/4 passed in 3.45s
```

**Some checks failed:**
```
  parallel_lint - OK. Time: 150ms
  phpcs_src - OK. Time: 890ms
  phpstan_src - KO. Time: 2.34s
  phpmd_src - OK. Time: 1.23s

  phpstan_src:
    /src/Foo.php:12  Access to undefined property $bar
    /src/Foo.php:34  Method doSomething() has no return type

Results: 3/4 passed in 3.45s
```

### Running manually

```bash
alfil flow qa                                       # Run a flow (group of jobs)
alfil flow qa --fast                                # Only staged files (accelerable jobs)
alfil flow qa --fast-branch                         # Only files changed vs the base branch
alfil flow qa --fast-dirty                          # Unified working tree (ideal for AI agents)
alfil flow qa --fast-dirty --format=json --no-reports  # AI-agent friendly: clean JSON, no side-effect files
alfil flow qa --fast-dirty --format=agent-hook      # Stop hook for AI agents (Claude Code, Copilot CLI): blocks the agent on failures
alfil flow qa --only-jobs=phpstan_src               # Run specific jobs from a flow
alfil flow tests --repeat=10                         # Run 10 times and report the flaky tests (reads each job's junit file)
alfil flow qa --dry-run                             # Show commands without executing
alfil job phpstan_src                               # Run a single job
alfil job phpstan_src --format=json                 # JSON output for CI integration
```

# 5. Configuration

Alfil uses a PHP configuration file (`alfil.php`) with three sections: **hooks**, **flows**, and **jobs**. It is looked up in `.alfil/`, then in the project root, then in `qa/`; `--config=PATH` names any other file.

Everything Alfil keeps in a project lives in [the `.alfil/` directory](https://wtyd.github.io/alfil/configuration/file/#the-alfil-directory): the configuration (`alfil.php` and your `alfil.local.php` override), the hook scripts (`hooks/`) and the run history (`history/`, which ignores itself in git).

```php
<?php
return [
    // Git hooks: map git events to flows/jobs
    'hooks' => [
        'command'    => 'php7.4 vendor/bin/alfil', // optional: customize the hook script command
        'pre-commit' => ['qa'],
        'pre-push'   => [
            ['flow' => 'full', 'only-on' => ['main', 'develop']], // only on these branches
        ],
    ],

    // Flows: named groups of jobs with shared execution options
    'flows' => [
        'options' => ['fail-fast' => false, 'processes' => 2], // global defaults
        'qa'   => ['jobs' => ['phpcbf_src', 'phpcs_src', 'phpmd_src', 'parallel_lint']],
        'full' => ['jobs' => ['phpstan_src', 'phpunit_all']],

        // CI flow that picks its mode per branch and declares intra-flow dependencies
        'ci' => [
            'on' => [
                'master' => ['execution' => 'full'],          // full on protected branches
                '*'      => ['execution' => 'fast-branch'],   // diff vs base everywhere else
            ],
            'jobs' => [
                'yarn_install',                                                  // installs node_modules
                ['job' => 'eslint_src',  'needs' => ['yarn_install']],            // waits for install
                ['job' => 'phpunit_all', 'only-files' => ['src/**', 'tests/**']], // admission gate
            ],
        ],
    ],

    // Jobs: individual QA tasks with declarative configuration
    'jobs' => [
        'phpcs_src' => [
            'type'     => 'phpcs',
            'paths'    => ['src'],
            'standard' => 'PSR12',
            'ignore'   => ['vendor'],
            // executable-path omitted: auto-detects vendor/bin/phpcs, then system PATH
        ],
        'phpcbf_src' => [
            'extends' => 'phpcs_src', // inherits paths, standard, ignore from phpcs
            'type'    => 'phpcbf',    // overrides type
        ],
        'phpmd_src' => [
            'type'            => 'phpmd',
            'executable-path' => 'tools/phpmd', // explicit path when not in vendor/bin
            'paths'           => ['src'],
            'rules'           => 'cleancode,codesize,naming,unusedcode',
        ],
        'parallel_lint' => [
            'type'    => 'parallel-lint',
            'paths'   => ['src'],
            'exclude' => ['vendor'],
        ],
        'phpstan_src' => [
            'type'  => 'phpstan',
            'level' => 8,
            'paths' => ['src'],
        ],
        'phpunit_all' => [
            'type'   => 'phpunit',
            'config' => 'phpunit.xml',
        ],
        'composer_audit' => [
            'type'   => 'custom', // run any command
            'script' => 'composer audit',
        ],
        'yarn_install' => [
            'type'   => 'custom', // one-liner; no path filtering
            'script' => 'yarn install --frozen-lockfile',
        ],
        'eslint_src' => [
            'type'            => 'custom',
            'executable-path' => 'npx eslint',    // structured mode: executable + paths
            'paths'           => ['resources/js'],
            'other-arguments' => '--fix',
            'accelerable'     => true,            // opt-in: filters paths to staged files with --fast
        ],
    ],
];
```

### Key concepts

* **Hooks** map git events (`pre-commit`, `pre-push`, etc.) to flows and jobs. Supports conditional execution by branch (`only-on` / `exclude-on`) and staged file patterns (`only-files` / `exclude-files`).
* **Flows** are named groups of jobs with shared options (`fail-fast`, `processes`, `time-budget`, `memory-budget`, `reports`). Reusable across hooks and directly executable from CLI. A flow can declare `on => [branch_pattern => attrs]` to pick its execution mode per branch (e.g. `full` on `master`, `fast-branch` elsewhere). Each entry in `jobs` accepts the plain job name **or** an object `{job, needs?, only-files?, exclude-files?}` to declare intra-flow dependencies and per-entry admission gates. Meta-flows (`flows.<X>.flows`) compose other flows in a single run.
* **Jobs** are individual QA tasks. Each declares a `type` and its arguments. Jobs can inherit from other jobs with `extends`. When `executable-path` is omitted, Alfil auto-detects the binary in `vendor/bin/`. Per-job thresholds (`warn-after`, `fail-after`, `memory`, `cores`) cap regressions, and `timeout` kills a job that hangs.
* **Execution modes**: `full` (default), `--fast` (only staged files), `--fast-branch` (only files changed vs base branch), `--fast-dirty` (unified working tree: dirty vs `HEAD` ∪ untracked — ideal for AI agentic hooks), `--files` / `--files-from` (explicit list).

See the [documentation site](https://wtyd.github.io/alfil/) for the full configuration reference.

# 6. Supported Tools

| Tool | Type | Description |
|---|---|---|
| [PHP CodeSniffer](https://github.com/PHPCSStandards/PHP_CodeSniffer) | `phpcs` / `phpcbf` | Code style checking and auto-fixing |
| [PHPStan](https://github.com/phpstan/phpstan) | `phpstan` | Static analysis |
| [Psalm](https://psalm.dev/) | `psalm` | Static analysis |
| [PHP Mess Detector](https://phpmd.org/) | `phpmd` | Code quality rules |
| [Parallel-lint](https://github.com/php-parallel-lint/PHP-Parallel-Lint) | `parallel-lint` | Syntax checking |
| [PHPUnit](https://phpunit.de/) | `phpunit` | Unit testing |
| [Paratest](https://github.com/paratestphp/paratest) | `paratest` | Parallel PHPUnit driver |
| [Pest](https://pestphp.com/) | `pest` | PHPUnit-based testing framework, Laravel's default runner (`vendor/bin/pest` or `php artisan test`) |
| [PHP CS Fixer](https://cs.symfony.com/) | `php-cs-fixer` | Code style auto-fixing |
| [Laravel Pint](https://laravel.com/docs/pint) | `pint` | Laravel's default code-style fixer, built on PHP CS Fixer (`--test` check mode, auto re-stage of fixes) |
| [Rector](https://getrector.com/) | `rector` | Automated code refactoring |
| [PHP Copy Paste Detector](https://github.com/sebastianbergmann/phpcpd) | `phpcpd` | Duplicate code detection |
| Inline command | `script` | Run one executable with fixed arguments (`executable-path` + `other-arguments`). No path filtering. |
| Any tool | `custom` | Run any binary with `script` (one-liner) or `executable-path` + `paths` (+ `accelerable: true` to opt into `--fast` / `--fast-branch` filtering) |
| Commit message | `commit-msg` | Validate the commit-message subject (declarative rules + `conventional-commits` preset), wired to Git's `commit-msg` hook. Runs inline, no shell. |

Two ways to run non-PHP tools:

* `script` — minimal, one-liner command for tools that don't take paths (`composer audit`, `npm audit`, etc.).
* `custom` — path-aware execution. Two modes: pass the full command in `script`, or declare `executable-path` + `paths` + optional `other-arguments`. Set `accelerable: true` to filter paths down to staged / branch-changed files when running with `--fast` / `--fast-branch`.

# 7. Commands

| Command | Description |
|---|---|
| `alfil flow <name>` | Run a single flow. |
| `alfil flows <name1> <name2>…` | Run multiple flows in a combined plan: ad-hoc list, declarative meta-flow, or mixed. Jobs deduped by first occurrence. |
| `alfil job <name>` | Run a single job. Pass extra args to the underlying tool with `--`: `alfil job phpunit -- --filter=MyTest`. |
| `alfil hook` | Install git hooks in `.alfil/hooks/` via `core.hooksPath`. |
| `alfil hook:clean` | Remove installed hooks (from `.alfil/hooks/` and from the pre-4.1 `.githooks/`). |
| `alfil status` | Show hook installation status. |
| `alfil cache:clear [jobs…]` | Clear QA tool cache files. Accepts job names, flow names, or no argument (clear all). |
| `alfil conf:init` | Generate the configuration file, `.alfil/alfil.php` (interactive or template). |
| `alfil conf:check` | Validate configuration with deep checks (paths, executables, configs, deprecations, did-you-mean for typos). |
| `alfil system:info` | Show CPU detection (cgroup-aware) and process configuration. |
| `alfil profile <flow>` | Chart a metric (`time`, `peak-memory`, `peak-cores`) across the flow's run history as a sparkline with min/p50/p95/max and a trend. Requires recorded runs (see `--save-history` / `history-size`). |
| `alfil profile:list <flow>` | List the runs persisted under `.alfil/history/` for a flow. |

### Common flags for `flow` / `flows` / `job`

| Flag | Purpose |
|---|---|
| `--mode=full\|fast\|fast-branch\|fast-dirty` / `--fast` / `--fast-branch` / `--fast-dirty` | Select execution mode. `fast` filters to staged files, `fast-branch` to files changed vs base branch, `fast-dirty` to the unified working tree (dirty vs `HEAD` ∪ untracked). |
| `--branch=X` *(`flow` only)* | Force branch name used to resolve `flows.<X>.on => [branch_pattern => …]`. Overrides CI env vars and `git rev-parse HEAD`. In `flows`/`job`, branch resolution falls back to `$ALFIL_BRANCH` / CI env / git. |
| `--files=a,b,c` / `--files-from=PATH` / `--exclude-pattern=glob` | Run against an explicit list of files (CSV, manifest, or with exclusion patterns). |
| `--processes=N`, `--fail-fast`, `--only-jobs=a,b`, `--exclude-jobs=a,b`, `--dry-run` | Control parallelism, fail-fast behaviour, and job selection. |
| `--format=text\|json\|junit\|sarif\|codeclimate` | Output format on stdout. JSON v2 schema is stable. |
| `--report-json=PATH`, `--report-junit=PATH`, `--report-sarif=PATH`, `--report-codeclimate=PATH` | Write structured reports to files (one or many at once). `--no-reports` skips the config-declared reports. |
| `--output=PATH` | Write the `--format=…` payload to a file instead of stdout. |
| `--show-progress` | Force progress to stderr even with a structured `--format` (CI dashboards). |
| `--stats` | Print a 5-column table (Job / Status / Time / Peak Cores / Peak Memory) plus temporal attribution at the end of the flow. Also exposes `stats` block in JSON v2. |
| `--save-history` *(`flow` / `flows`)* | Persist this run under `.alfil/history/` so `profile` can chart its trend (opt-in; never on `--dry-run`). |
| `--warn-after=N`, `--fail-after=N`, `--no-time-budget` | Override flow time-budget thresholds (seconds). |
| `--memory-warn-above=MB`, `--memory-fail-above=MB`, `--no-memory-budget`, `--allocator=fifo\|greedy` | Override memory-budget thresholds and 2D allocator strategy. |

See the [documentation site](https://wtyd.github.io/alfil/) for the full command reference.

# 8. Documentation

Full documentation is available at **[wtyd.github.io/alfil](https://wtyd.github.io/alfil/)**, including:

- [Getting Started](https://wtyd.github.io/alfil/getting-started/installation/) — installation, first config, first hook.
- [Configuration Reference](https://wtyd.github.io/alfil/configuration/) — hooks, flows, jobs, options.
- [Tools Reference](https://wtyd.github.io/alfil/tools/) — all keywords for each QA tool.
- [CLI Reference](https://wtyd.github.io/alfil/cli/) — every command with options and examples.
- [How-To Guides](https://wtyd.github.io/alfil/how-to/) — parallel execution, CI/CD, frontend tools, [AI agent hooks](https://wtyd.github.io/alfil/how-to/ai-hooks/), etc.
- [Migration](https://wtyd.github.io/alfil/migration/) — to 4.1 (the `.alfil/` directory), from GitHooks 3.x or v2, from GrumPHP or CaptainHook.
- [Comparison](https://wtyd.github.io/alfil/comparison/) — Alfil vs GrumPHP vs CaptainHook.
- [Changelog](https://wtyd.github.io/alfil/changelog/) — what's new in each version.

# 9. Contributing
Contributions are welcome! Send a [pull request](https://github.com/Wtyd/alfil/pulls) or open an [issue](https://github.com/Wtyd/alfil/issues). See the [Contributing](https://github.com/Wtyd/alfil/wiki/Contributing) guide.

# 10. License
The MIT License (MIT). Please see [License File](/LICENSE) for more information.
