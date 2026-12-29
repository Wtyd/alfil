# PHP CS Fixer

Automatic coding-style fixer. Applies or checks a set of fixing rules against your codebase.

- **Type:** `php-cs-fixer`
- **Accelerable:** Yes
- **Default executable:** `vendor/bin/php-cs-fixer`
- **Subcommand:** `fix`

## Keywords

| Keyword | Type | Description | Example |
|---|---|---|---|
| `config` | String | Path to PHP CS Fixer configuration file. | `'.php-cs-fixer.php'`, `'qa/.php-cs-fixer.dist.php'` |
| `rules` | String | Rule set to apply (comma-separated or JSON). | `'@PSR12'`, `'@Symfony,-yoda_style'` |
| `dry-run` | Boolean | Do not modify files; report fixes only. | `true`, `false` |
| `diff` | Boolean | Show a diff for each file fixed. | `true`, `false` |
| `allow-risky` | String | Allow risky rules (`'yes'` or `'no'`). | `'yes'`, `'no'` |
| `using-cache` | String | Enable the fixer cache (`'yes'` or `'no'`). | `'yes'`, `'no'` |
| `cache-file` | String | Path to the cache file. | `'.php-cs-fixer.cache'`, `'var/cache/cs-fixer.cache'` |
| `paths` | Array | Directories or files to analyze. | `['src']`, `['src', 'app']` |

Plus all [common keywords](../configuration/jobs.md#common-keywords).

## Examples

Minimal:

```php
'cs_fixer_src' => [
    'type'  => 'php-cs-fixer',
    'paths' => ['src'],
],
```

Full:

```php
'cs_fixer_src' => [
    'type'        => 'php-cs-fixer',
    'paths'       => ['src', 'app'],
    'config'      => 'qa/.php-cs-fixer.dist.php',
    'dry-run'     => false,
    'diff'        => true,
    'allow-risky' => 'yes',
    'using-cache' => 'yes',
    'cache-file'  => '.php-cs-fixer.cache',
],
```

Declare `config` or `rules`, not both: PHP CS Fixer refuses to run with the two of them and the job fails.

## Fix mode vs dry-run

By default, `php-cs-fixer` modifies files in place. In a `pre-commit` hook, run it with [`execution: fast`](../configuration/hooks.md#hook-ref-execution-mode) so it only touches the staged files. Alfil automatically re-stages modified files (`fixApplied: true` in the JSON output) so fixes are included in the commit.

To run in check-only mode (for CI), set `dry-run: true` or pass the flag to the tool, after `--`:

```bash
alfil job cs_fixer_src -- --dry-run
```

!!! warning "`--dry-run` before the `--` is Alfil's own"
    `alfil job cs_fixer_src --dry-run` prints the command without running it and always exits `0`: it checks nothing.

In dry-run mode `fixApplied` is always `false` and the exit code is non-zero if any file would have been changed.

## Cache

Default cache location: `.php-cs-fixer.cache` in the project root (or the path specified by `cache-file`). Cleared with `alfil cache:clear cs_fixer_src`.

## See also

- [Jobs reference](../configuration/jobs.md) — common keywords.
- [Rector](rector.md) — the other automatic refactoring job type shipped in v3.2.
- [`alfil cache:clear`](../cli/cache-clear.md) — clear the fixer cache.
