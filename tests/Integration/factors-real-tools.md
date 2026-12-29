# Factor tables — with the tools in vendor/

What only the tool can say: that a flag exists, and what it does with its value. The commands are in
`tests/Unit/Jobs/JobBuildCommandTest.php`. A tool that is not in `vendor/bin` skips its row.

## 1. Flag × tool — `ToolFlagsExistTest`

Invariant: every flag in the `ARGUMENT_MAP` of a type is in the help of its tool, in the version there is.

| Tool | Left out |
|---|---|
| phpstan | `clear-result-cache`: it is a command, not a flag of `analyse` |
| phpcpd | `acknowledged` and `preset`: they are of phpcpd-next, another package with the same binary |
| phpcs, phpmd, phpunit, paratest, psalm, parallel-lint, php-cs-fixer, rector | nothing |

No row: pest and pint, which are not in `vendor/`, and phpcbf, which has the flags of phpcs but does not list
them all.

## 2. List of groups × runner — `PhpunitGroupListTest`

Three tests, in the groups `unit`, `slow` and `quarantine`.

| | `group: unit,slow` | `exclude-group: slow,quarantine` |
|---|---|---|
| phpunit | runs `unit` and `slow` | runs `unit` |
| paratest | the same | the same |

Pathological: a flag for each group. The command looks right, and PHPUnit 9 runs only the last one. With two
groups in the list it shows; with one it does not.
