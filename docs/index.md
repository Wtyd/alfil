---
hide:
  - navigation
---

# Alfil

**One config. Every QA tool. Every git hook.**

Alfil is a standalone CLI tool for managing git hooks and running QA tools in PHP projects. Distributed as a `.phar` binary, it keeps its dependencies completely isolated from your project.

<div class="grid cards" markdown>

-   :material-package-variant-closed:{ .lg .middle } **Standalone binary**

    ---

    Distributed as `.phar` — its dependencies never interfere with your project's `composer.json`.

-   :material-file-cog:{ .lg .middle } **Unified configuration**

    ---

    One file (`alfil.php`) configures all QA tools, hooks, and execution options.

-   :material-layers-triple:{ .lg .middle } **Hooks, Flows, Jobs**

    ---

    Declarative architecture with parallel execution, fail-fast, conditional execution by branch or staged files.

-   :material-language-javascript:{ .lg .middle } **Language agnostic**

    ---

    The `custom` job type runs any command — ESLint, Prettier, `composer audit`, shell scripts — from the same config.

</div>

## Quick start

```bash
composer require --dev wtyd/alfil   # Install
alfil conf:init                     # Generate configuration (interactive)
alfil hook                          # Install git hooks
```

That's it. On your next commit, all configured QA tools run automatically.

## What it looks like

**All checks passed** (the output of each tool, under its `--- job ---` header, is left out):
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

## Supported tools

| Tool | Type | Description |
|---|---|---|
| [PHPStan](https://github.com/phpstan/phpstan) | `phpstan` | Static analysis |
| [Psalm](https://psalm.dev/) | `psalm` | Static analysis |
| [PHP CodeSniffer](https://github.com/squizlabs/PHP_CodeSniffer) | `phpcs` | Code style checking |
| [PHP Code Beautifier](https://github.com/squizlabs/PHP_CodeSniffer) | `phpcbf` | Auto-fix code style violations |
| [Laravel Pint](https://laravel.com/docs/pint) | `pint` | Code style auto-fixing (Laravel preset) |
| [PHP CS Fixer](https://github.com/PHP-CS-Fixer/PHP-CS-Fixer) | `php-cs-fixer` | Code style auto-fixing (rule-set based) |
| [Rector](https://github.com/rectorphp/rector) | `rector` | Automated refactoring and modernisation |
| [PHP Mess Detector](https://phpmd.org/) | `phpmd` | Code quality rules |
| [Parallel-lint](https://github.com/php-parallel-lint/PHP-Parallel-Lint) | `parallel-lint` | Syntax checking |
| [PHPUnit](https://phpunit.de/) | `phpunit` | Unit testing |
| [Paratest](https://github.com/paratestphp/paratest) | `paratest` | Parallel PHPUnit runner |
| [Pest](https://pestphp.com/) | `pest` | Testing, coverage and mutation testing |
| [PHP Copy Paste Detector](https://github.com/phpcpd-next/phpcpd) | `phpcpd` | Duplicate code detection |
| [Commit message](tools/commit-msg.md) | `commit-msg` | Validates the commit message (Conventional Commits or your own rules) |
| Any command | `custom` | Run any shell command — ESLint, Prettier, `composer audit`, etc. |
| Any command | `script` | One executable plus fixed arguments, no path handling. Prefer `custom` for new configs. |

See the [Tools Reference](tools/index.md) for per-tool configuration, accelerability and internal threading.

## Sample configuration

```php
<?php
return [
    'hooks' => [
        'pre-commit' => ['qa'],
        'pre-push'   => [
            ['flow' => 'full', 'only-on' => ['main', 'develop']],
        ],
    ],

    'flows' => [
        'options' => ['fail-fast' => false, 'processes' => 2],
        'qa'   => ['jobs' => ['phpcs_src', 'phpmd_src', 'phpstan_src', 'parallel_lint']],
        'full' => ['jobs' => ['phpstan_src', 'phpunit_all']],
    ],

    'jobs' => [
        'phpcs_src' => [
            'type'     => 'phpcs',
            'paths'    => ['src'],
            'standard' => 'PSR12',
        ],
        'phpmd_src' => [
            'type'  => 'phpmd',
            'paths' => ['src'],
            'rules' => 'cleancode,codesize,naming,unusedcode',
        ],
        'phpstan_src' => [
            'type'  => 'phpstan',
            'level' => 8,
            'paths' => ['src'],
        ],
        'parallel_lint' => [
            'type'    => 'parallel-lint',
            'paths'   => ['src'],
            'exclude' => ['vendor'],
        ],
        'phpunit_all' => [
            'type'   => 'phpunit',
            'config' => 'phpunit.xml',
        ],
        'composer_audit' => [
            'type'   => 'custom',
            'script' => 'composer audit',
        ],
    ],
];
```

`conf:check` accepts it with two warnings, both about sizing: PHPStan starts more workers than the `processes` of the flow, and there is no `memory-budget`. See [Parallel execution](how-to/parallel-execution.md) to adjust them to your machine.

Need budgets, meta-flows, files mode, multi-report, per-branch execution (`on`), intra-flow dependencies (`needs`), per-entry admission (`only-files` / `exclude-files`) or the `--fast-dirty` mode for AI agentic hooks? See [Advanced configuration](configuration/options.md) and the [changelog](changelog.md).

[Get started](getting-started/installation.md){ .md-button .md-button--primary }
[Configuration reference](configuration/index.md){ .md-button }
[Compare with alternatives](comparison.md){ .md-button }
