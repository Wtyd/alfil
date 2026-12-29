# Tool output fixtures — BUG-1 regression suite

Capturas reales (exit code, stdout, stderr, comando) de cada QA tool cuando
se la ejecuta contra distintos escenarios. Generadas durante el QA de
v3.3.3 (BUG-1: fast-branch ignora exclusiones internas del tool).

Sirven para escribir tests unitarios que **doblan** la ejecución del proceso
con estas salidas reales — sin necesitar la tool real instalada en el runner.

## Layout

```
{tool}/
  {scenario}.cmd       ← comando shell que se ejecutó
  {scenario}.exit      ← exit code (1 línea)
  {scenario}.stdout    ← stdout capturado
  {scenario}.stderr    ← stderr capturado
```

## Capturar una muestra

Hay que lanzar la tool **dentro y fuera de un agente de IA**: algunas, como pint, cambian su salida cuando las lanza un
agente, y lo que ejecuta Claude siempre está dentro. Fuera: `env -i HOME="$HOME" PATH="$PATH" vendor/bin/<tool> …`.
Si salen distintas, se guardan las dos. El porqué, en el paso 7 de `.claude/skills/add-tool/SKILL.md`.

## Escenarios

- `A_valid_php`             — fichero PHP válido (control: la tool procesa normalmente).
- `B_php_out_of_scope`      — fichero PHP fuera del directorio típico de la tool.
- `C_md` / `C_json`         — fichero no-PHP (verifica que la tool no crashea).
- `D_excluded_all`          — config interna de la tool excluye TODO el input → trigger BUG-1.
- `E_mixed_md_php`          — argumento mixto (no-PHP + PHP).
- `F_json_errors`           — dos avisos por tool, en el formato que Alfil le pide para los informes. La
  raíz del proyecto va como `__CWD__`. Capturadas fuera de un agente de IA; dentro salen iguales.

## Tools cubiertas (versiones del momento de captura)

| Tool | Versión | Notas |
|---|---|---|
| phpstan | 2.2.x-dev · 2.4.1 (F) | **Dispara BUG-1** en escenario D (exit 1 + "No files found to analyse") |
| phpcs (Squiz) | 3.13.6 · 3.13.7 (F) | Exit 0 silente — no necesita reinterpretación |
| phpcs (PHPCSStandards 4.x) | 4.0.1 | **Dispara BUG-1 con exit 16** + "All specified files were excluded" (carpeta `phpcs-4.0.1/`) |
| phpcbf | 3.13.6 | Hereda phpcs |
| phpmd | 2.15.0 | Tolera nativamente (exit 1 con error reporting, no por empty set) |
| parallel-lint | 1.4.0 | Procesa todo como PHP (no respeta excludes en args) |
| psalm | 6.x-dev · 5.26.1 (F) | Respeta ignoreFiles silenciosamente |
| rector | 2.4.3 | Procesa silenciosamente |
| php-cs-fixer | 3.95.1 | Sobreescribe paths con args, procesa solo PHP |
| phpunit | 9.6.34 | A_passing / B_failing |
| pint | 1.33.0 y 1.20.0 | Escenarios propios: el mismo fichero dentro de un agente de IA (A), donde da otro formato, y fuera (B, y C con la versión vieja) |
| phpcpd | 6.0.3 | Sin estado especial |
| phpcpd-next | 2.0.1 | Carpeta `phpcpd-next/`, capturada con PHP 8.4 (FEAT-47): cabeza de clon con etiquetas y puntuación, ledger `--acknowledged`, `--verbose`, triage y huérfanos. Escenarios propios, no los A–E |

## Capturas adicionales via githooks (`_via-githooks/`)

Outputs JSON estructurados del wrapper (`githooks job/flow --format=json`)
para validar la reinterpretación a `skipped: true`:

- `phpstan_excluded_BUG1.json` — escenario D, debe salir `skipped: true`.
- `phpcs4_excluded_BUG1.json` — phpcs 4.0.1 exit 16, debe salir `skipped: true`.
- `phpstan_real_error.json` — error real, debe salir `success: false skipped: false`.
- `fastbranch_BUG1.json` — escenario real del cliente (PROD-4492).
