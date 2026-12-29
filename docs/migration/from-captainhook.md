# From CaptainHook

## Concept mapping

| CaptainHook | Alfil |
|---|---|
| `captainhook.json` | `alfil.php` |
| Hook events | `hooks` section |
| Actions (PHP classes) | `jobs` (declarative config) |
| Conditions (PHP classes) | `only-on`, `exclude-on`, `only-files`, `exclude-files` |
| `options` in actions | Type-specific keywords in jobs |

## Key difference

CaptainHook uses **PHP classes** as actions — you write or reference a class that implements an interface. Alfil uses **declarative configuration** — you specify the tool type and its arguments, and Alfil builds the shell command.

## Example migration

**CaptainHook (`captainhook.json`):**
```json
{
  "pre-commit": {
    "actions": [
      {
        "action": "\\CaptainHook\\App\\Hook\\Composer\\Action\\CheckLockFile"
      },
      {
        "action": "phpstan analyse src --level 8"
      },
      {
        "action": "phpcs --standard=PSR12 src"
      }
    ]
  },
  "pre-push": {
    "actions": [
      {
        "action": "vendor/bin/phpunit"
      }
    ]
  }
}
```

**Alfil (`alfil.php`):**
```php
<?php
return [
    'hooks' => [
        'pre-commit' => ['qa'],
        'pre-push'   => ['test'],
    ],

    'flows' => [
        'qa'   => ['jobs' => ['composer_audit', 'phpstan_src', 'phpcs_src']],
        'test' => ['jobs' => ['phpunit_all']],
    ],

    'jobs' => [
        'composer_audit' => [
            'type'   => 'custom',
            'script' => 'composer audit',
        ],
        'phpstan_src' => [
            'type'  => 'phpstan',
            'level' => 8,
            'paths' => ['src'],
        ],
        'phpcs_src' => [
            'type'     => 'phpcs',
            'standard' => 'PSR12',
            'paths'    => ['src'],
        ],
        'phpunit_all' => [
            'type'   => 'phpunit',
            'config' => 'phpunit.xml',
        ],
    ],
];
```

## Key differences

| Feature | CaptainHook | Alfil |
|---|---|---|
| **Distribution** | Composer dependency | `.phar` standalone (isolated) |
| **Config format** | JSON | PHP |
| **Actions** | PHP classes or shell commands | Declarative config (type + keywords) |
| **Conditions** | PHP condition classes | Glob patterns (`only-on`, `only-files`) |
| **Parallel execution** | Not built-in | `processes` with thread budget |
| **Fast mode** | Not built-in | `--fast` + `--fast-branch` |
| **Output** | Text | Text, JSON, JUnit, SARIF, Code Climate |
| **Job inheritance** | Not supported | `extends` |

## Steps

1. Create `alfil.php` based on your `captainhook.json` (see example above).
2. Install Alfil: `composer require --dev wtyd/alfil`
3. Install hooks: `alfil hook`
4. Validate: `alfil conf:check`. With the example it warns about the workers of PHPStan: see [Parallel execution](../how-to/parallel-execution.md).
5. Remove CaptainHook: `composer remove --dev captainhook/captainhook`
6. Delete `captainhook.json`.
