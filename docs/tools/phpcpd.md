# PHP Copy Paste Detector

Detects duplicate code in your project.

The type runs either of the two packages that install `vendor/bin/phpcpd`:

- [phpcpd-next](https://github.com/phpcpd-next/phpcpd) (`phpcpd-next/phpcpd`), the recommended one. It is maintained and needs PHP 8.4 or later in the project.
- [sebastian/phpcpd](https://github.com/sebastianbergmann/phpcpd), the original. It is abandoned on Packagist, and `conf:check` reports it as a deprecation when it is installed. Alfil keeps running it.

- **Type:** `phpcpd`
- **Accelerable:** No (needs the full codebase for duplication detection)
- **Default executable:** `vendor/bin/phpcpd`

## Keywords

| Keyword | Type | Description | Example |
|---|---|---|---|
| `paths` | Array | Directories to check. | `['src']`, `['./']` |
| `exclude` | Array | Paths to exclude. | `['vendor']`, `['vendor', 'tests']` |
| `min-lines` | Integer | Minimum identical lines to detect. | `5`, `10` |
| `min-tokens` | Integer | Minimum identical tokens to detect. | `70`, `100` |
| `acknowledged` | String | phpcpd-next only. The ledger of the duplication the project has decided to live with (`--acknowledged`). | `'.phpcpd-acknowledged'` |
| `preset` | String | phpcpd-next only. A framework preset that sets paths, suffixes and excludes (`--preset`). | `'laravel'` |

Any other phpcpd-next option goes in `other-arguments`.

Plus all [common keywords](../configuration/jobs.md#common-keywords).

## Examples

Minimal:

```php
'phpcpd_src' => [
    'type'  => 'phpcpd',
    'paths' => ['src'],
],
```

Full:

```php
'phpcpd_src' => [
    'type'       => 'phpcpd',
    'paths'      => ['src'],
    'exclude'    => ['vendor', 'tests'],
    'min-lines'  => 5,
    'min-tokens' => 70,
],
```

With phpcpd-next and its ledger:

```php
'phpcpd_app' => [
    'type'         => 'phpcpd',
    'paths'        => ['app'],
    'exclude'      => ['config', 'resources/lang'],
    'acknowledged' => '.phpcpd-acknowledged',
],
```

## Moving to phpcpd-next

phpcpd-next installs the same binary and accepts the same `exclude`, `min-lines` and `min-tokens`, so the job does not change:

```bash
composer remove --dev sebastian/phpcpd
composer require --dev phpcpd-next/phpcpd
```

Four differences to know:

- **A finding in the ledger still fails the job.** phpcpd-next demotes an acknowledged duplication but still exits with 1, by design. The job is KO even when every finding is demoted. In [Code Climate and SARIF](../how-to/output-formats.md) the demoted findings are `info` (`note` in SARIF) and their message ends with the reason, for example `Demoted: acknowledged.`
- **`paths` must be directories.** phpcpd-next scans directories: given a single file it answers `No files found to scan.`
- **The default `min-tokens` is 100**, against 70 in sebastian/phpcpd. Set `min-tokens` to keep the old threshold.
- **`min-lines` does not apply to every finding.** phpcpd-next also reports the clones it calls *reordered*, whatever their number of lines.

## Why not accelerable?

phpcpd detects duplicated code across the entire codebase. Analyzing only staged files would miss duplications between staged and non-staged code.
