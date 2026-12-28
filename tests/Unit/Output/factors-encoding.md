# Tabla de factores — bytes que el formato del informe no admite

Componentes: `format()` de `JsonResultFormatter`, `JunitResultFormatter`, `ClaudeCodeResultFormatter`,
`CodeClimateResultFormatter` y `SarifResultFormatter`.

Invariantes:

- (a) un byte que el formato no admite cuesta ese carácter, que sale como `U+FFFD`, y nada más: el informe se
  puede leer y trae todo lo demás, también lo de los otros jobs;
- (b) lo que el formato sí admite sale tal cual.

Clase patógena: `json_encode` devuelve `false` para el documento entero y `DOMDocument` escribe un XML que no se
puede volver a leer. En los dos, un job deja sin informe a todos los del run.

## Factores

| Factor | Clases de equivalencia | Valores |
|---|---|---|
| F1 — bytes | latin-1, UTF-8 cortado (principio y final), sustituto UTF-16, control, nulo, `ESC` que no es ANSI, no-carácter, válidos | `\xf1`, `\xe2\x82`, `\xed\xa0\x80`, `\x08`, `\x00`, `\x1b(B`, `U+FFFE`, `ñ`, emoji, tabulador y salto de línea |
| F2 — formato | JSON, JUnit, agent-hook, Code Climate, SARIF | los cinco |
| F3 — dónde | salida de la herramienta, nombre del flow, nombre del job, comando, rutas, motivo del salto y de la muerte | los que lleva cada formato |
| F4 — otros jobs | uno más que falla | siempre |

## Decision table

| F1 | JSON y agent-hook | JUnit |
|---|---|---|
| no es UTF-8 (latin-1, cortado, sustituto) | `U+FFFD` | `U+FFFD` |
| control, nulo, `ESC` suelto, no-carácter | tal cual: JSON los admite | `U+FFFD`: XML 1.0 no los admite, y el nulo cortaba el texto |
| válido | tal cual | tal cual |

El nombre del flow y el del job vienen de `alfil.php`, que puede estar guardado en latin-1. Code Climate y SARIF
solo llevan lo que sale de los parsers, y ahí el byte entra por la ruta de un duplicado de phpcpd.

## Cobertura

| Fila | Test |
|---|---|
| F1 × {JSON, JUnit, agent-hook}, con F4 | `ReportEncodingTest::a_byte_the_format_does_not_admit_costs_only_that_character` |
| F3 × {JSON, JUnit} | `ReportEncodingTest::any_text_of_the_run_can_carry_the_byte` |
| Code Climate y SARIF | `a_file_name_that_is_not_utf8_…` de `CodeClimateResultFormatterTest` y `SarifResultFormatterTest` |
| agent-hook × evento | `ClaudeCodeResultFormatterTest::it_wraps_the_reason_in_the_shape_of_the_hook_event` |
| historial | `RunHistoryStoreTest::it_keeps_a_run_whose_tool_prints_bytes_that_are_not_utf8` |
| binario distribuido | `OutputFormatsReleaseTest::phar_reports_the_run_when_a_tool_prints_bytes_that_are_not_utf8`, `CodeQualityReportsReleaseTest::phar_keeps_the_issues_when_a_file_name_is_not_utf8` |
