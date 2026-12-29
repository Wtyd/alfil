# Configuration File

## File format

PHP is the primary format. The file must return a PHP array:

```php
<?php
return [
    'hooks' => [ ... ],
    'flows' => [ ... ],
    'jobs'  => [ ... ],
];
```

YAML (`githooks.yml`) is **not supported since 4.0**: a `.yml` passed with `--config`, or left behind in the project root or `qa/` with no `alfil.php` or `githooks.php` to read, is rejected with a message pointing at [the migration](../migration/v2-to-v3.md). Next to a PHP configuration, the `.yml` is not read and nothing mentions it. The same goes for the v2 `Options` / `Tools` shape in a PHP file.

## Search paths

Alfil searches for the configuration file in this order:

1. `./.alfil/alfil.php` — since 4.1, where [`conf:init`](../cli/conf-init.md) creates it
2. `./alfil.php`
3. `./qa/alfil.php`
4. `./githooks.php` — the pre-4.0 name, deprecated (removed in 5.0)
5. `./qa/githooks.php` — same

The first one found is used. `alfil.php` in the project root and in `qa/` are not deprecated: put the file where it suits the project. When `.alfil/alfil.php` exists and another of these files does too, the run names each file it leaves unread (`'alfil.php' is ignored: '.alfil/alfil.php' takes precedence.`), and a `.local.php` override that stayed behind in the root or in `qa/` gets the same treatment — it is no longer applied, so it has to move with the main file.

A `githooks.php` found this way works as before and the run reports a `config-file-rename` deprecation; rename it to `alfil.php` (and its `githooks.local.php`, if any, to `alfil.local.php`). The new name wins over the location: `qa/alfil.php` is used before a root `githooks.php`, and a `githooks.php` left next to an `alfil.php` is reported as ignored. A `--config` path is used as given and never flagged, whatever its name.

Use `--config=path` on any command to specify a custom path. Without one, and with no file in any of these locations, the commands that need it (`flow`, `flows`, `job`, `conf:check`, `status`) stop with `Configuration file not found. Expected alfil.php in .alfil/, in the project root or in qa/ (or pass --config=PATH).` `system:info` answers without it, and `alfil hook` makes the [minimal install](../cli/hook.md#legacy-mode).

## The `.alfil/` directory

Since 4.1 everything Alfil reads and writes in a project has one place:

```text
.alfil/
├── alfil.php          # the configuration (commit it)
├── alfil.local.php    # your local override (ignore it)
├── hooks/             # the hook scripts `alfil hook` installs (commit them)
└── history/           # the run history `profile` reads (ignores itself)
```

`history/` carries its own `.gitignore`, written by Alfil, so nothing of it shows up in `git status` and the project's `.gitignore` needs no entry for it.

Nothing has to move for a project that predates the directory. Each part is looked up on its own, the new location first, the old one after it:

| | Since 4.1 | Still read |
|---|---|---|
| Configuration | `.alfil/alfil.php` | `alfil.php`, `qa/alfil.php`; `githooks.php` (deprecated) |
| Hooks | `.alfil/hooks/` | `.githooks/` (deprecated, removed in 5.0) — see [Moving the hooks](../cli/hook.md#moving-the-hooks-from-githooks) |
| Run history | `.alfil/history/` | `.githooks/history/`, read together with the new one |

[Upgrading to 4.1](../migration/to-4-1.md) is the step-by-step guide for moving each of the three.

## Local override (`alfil.local.php`)

Alfil looks for an `alfil.local.php` file in the same location as `alfil.php`. If found, its contents are merged over the main configuration using `array_replace_recursive`. The override pairs with the main file by name (`githooks.php` pairs with `githooks.local.php`); an override whose name does not match its main file is not merged, and the run says which file to rename.

This allows each developer to customize their environment without modifying the shared configuration. Add `alfil.local.php` to your `.gitignore`.

```php
<?php
// alfil.local.php — Docker user
return [
    'flows' => [
        'options' => [
            'executable-prefix' => 'docker exec -i app',
        ],
    ],
];
```

```php
<?php
// alfil.local.php — Laravel Sail user
return [
    'flows' => [
        'options' => [
            'executable-prefix' => './vendor/bin/sail exec laravel.test',
        ],
    ],
];
```

Nothing can go before `<?php` in either file, not even a comment or a blank line: PHP prints it, and it ends up in front of the JSON and of every report written to stdout.

Developers with native PHP don't need a local file at all. The shared `alfil.php` stays clean, with no environment-specific references.

See [Options: executable-prefix](options.md#executable-prefix) for details on how the prefix is applied.
See [How-To: Docker & Local Override](../how-to/docker-local-override.md) for practical examples.

## Generate

```bash
alfil conf:init             # Interactive setup
alfil conf:init -n          # Copy template (non-interactive)
```

See [`conf:init`](../cli/conf-init.md) for details.

## Validate

```bash
alfil conf:check
```

Checks:

- File exists in the expected location.
- Structure is correct (hooks/flows/jobs).
- Job types are supported.
- Argument types are valid (paths must be array, rules must be string, etc.).
- Flow and hook references point to existing jobs/flows.
- Hook names are valid git events.
- Unknown keys are detected (warnings).
- Executables, paths, and config files exist on disk (deep validation).

See [`conf:check`](../cli/conf-check.md) for details.

## Migrate from v2

4.0 has no migrator: a v2 configuration (`Options` / `Tools`, PHP or YAML) is migrated with GitHooks 3.8 (`conf:migrate`) before upgrading, or rewritten by hand. See [Upgrading from v2](../migration/v2-to-v3.md).
