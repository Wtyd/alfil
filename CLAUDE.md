# CLAUDE.md

## Idioma

Responde siempre en castellano (español de España).

## Qué es este proyecto

**Alfil** (`wtyd/alfil`, antes GitHooks / `wtyd/githooks` hasta la 3.x) es una herramienta CLI en PHP distribuida como `.phar`, construida con Laravel Zero. Gestiona git hooks y ofrece una interfaz unificada para ejecutar herramientas de QA (phpstan, phpmd, phpcs, phpunit, psalm, etc.) contra un código fuente. Se distribuye como binario standalone para no interferir con las dependencias Composer del proyecto destino.

## Proceso de trabajo

### Antes de empezar cualquier tarea

1. **Verificar rama:** Asegúrate de estar en una rama de tarea con formato `gh-{ID}` (ej: `gh-42`). Si estás en `master`, pregunta al usuario antes de continuar.
2. **Leer antes de escribir:** No propongas cambios en código que no hayas leído.
3. **Tabla de factores (estrategia de tests):** Si la tarea toca un componente con varios factores interactuando — scheduler/admission, parsers de config con guards compuestos, resolvers de input files, matchers de condiciones, validadores, mergers de options — redacta la tabla de factores **antes** de escribir código o tests. Identifica factores con poder de cambiar el output, sus clases de equivalencia, valores en frontera (AVL), y la decision table o el pairwise mínimo. Sin esto, los tests acaban siendo "un escenario, un test" y dejan clases adversarias sin cubrir. Ver `.claude/skills/php-test-creator/SKILL.md` capítulo **"Diseño de tests por factores"**.
4. **Ediciones mínimas:** Toca solo lo que el requisito exige. No reformatees, renombres ni refactorices de paso código no relacionado con la tarea, aunque "ya que estás". Respeta los patrones e idioms del fichero que editas en vez de imponer un estilo nuevo. Los cambios oportunistas inflan el diff, ocultan el cambio real en la review y son la causa típica de regresiones colaterales.

### Tareas grandes (nueva feature, nueva tool, refactor)

1. **Analizar** — Leer los ficheros involucrados, identificar qué tipo de tarea es y qué skills aplican.
2. **Tabla de factores** — Si el cambio toca un componente listado en el punto 3 de "Antes de empezar", redactar la tabla antes del plan. Incluirla literalmente en el documento de plan.
3. **Resolver dudas** — Si hay cualquier ambigüedad sobre el alcance, los casos de uso o el comportamiento esperado, preguntar al usuario **antes** de entrar en modo plan. No asumir.
4. **Planificar** — Entrar en modo plan (`/plan`). El plan debe incluir un apartado **"Qué y por qué"** que explique qué se va a hacer y la justificación de cada decisión relevante. Listar ficheros a crear/modificar, explicar enfoque y trade-offs. No escribir código.
5. **Validar** — Esperar confirmación del usuario antes de ejecutar.
6. **Ejecutar** — Implementar paso a paso, siguiendo la skill correspondiente.
7. **Verificar** — Ejecutar los checks automáticamente (ver sección "Verificación").
8. **Reportar** — Resumen de ficheros creados/modificados y estado de los checks.

### Tareas pequeñas (bug fix, cambio menor)

Analizar → (Tabla de factores si aplica) → Ejecutar → Verificar. Sin modo plan ni validación previa.

**Bug fix con tabla de factores obligatoria** cuando el bug es del tipo "deadlock / race / interacción de flags / guard que no protege todos los caminos". En esos casos, el test que cierra el bug debe ser un `@dataProvider` que cubra **toda la decision table** o el pairwise del componente, no solo el escenario que lo disparó. Tests "un escenario, un fix" en estos componentes son la causa probada de que el mismo invariante se re-rompa por otra ruta semanas después.

### Verificación (siempre, al terminar)

El orden de verificación depende del contexto:

| Contexto | Orden |
|---|---|
| **Feature nueva** | Tabla de factores → Código → QA sobre `src/` → Tests parametrizados que cubren la tabla → QA completo |
| **Añadir tests** | Tabla de factores del componente → Tests hasta que pasen → QA completo al final |
| **Bug fix simple** | Fix → Test que reproduzca → QA completo |
| **Bug fix de invariante / interacción** (deadlock, race, guard, flags combinados) | Tabla de factores con la clase patógena → Test parametrizado que cubre la tabla → Fix → QA completo |
| **Refactor** | Tabla de factores del componente → QA + Tests antes (baseline) → Refactor → QA + Tests después |

```bash
# Tests (usar php7.4 por defecto)
php7.4 vendor/bin/phpunit --order-by random

# QA tools (v3)
php7.4 alfil flow qa
```

Si algún check falla, seguir la skill `qa-workflow` para gestionar las violaciones (corregir, suprimir o documentar según criterio).

**Si se usó una skill, verificar CADA punto de su checklist antes de reportar.** Leer los ficheros implicados y confirmar que los cambios están presentes — no asumir que está hecho.

### Commits

Formato **Conventional Commits**: `tipo(ámbito): descripción`

```
feat(phpunit): add support for phpunit as QA tool
fix(ConfigurationFile): handle empty Options tag gracefully
test(ComposerUpdater): add unit tests for version path resolution
refactor(FastExecution): simplify file filtering logic
```

**Nunca commitear automáticamente.** Proponer commit cuando haya una unidad de código autosuficiente — funcionalidad que aunque no esté acabada, esté operativa y no rompa nada.

### Señales de alarma (cuándo parar)

Dos umbrales para evitar bucles improductivos:

- **3 ediciones sobre el mismo fichero en la misma tarea** → parar, re-leer el requisito original del usuario y confirmar que el enfoque sigue siendo correcto antes de seguir editando.
- **2 fallos consecutivos del mismo tipo de acción** (mismo test falla, mismo comando rompe, misma edición genera el mismo error) → parar, diagnosticar la causa raíz. Si no está clara, resumir lo intentado y preguntar al usuario en vez de reintentar.

## Entorno de ejecución

El contenedor tiene PHP 7.0 a 8.4. Se invocan como `php7.0`, `php7.1`, ..., `php8.4`. La versión por defecto (`php`) es 8.4.

**Regla:** usar siempre `php7.4` para desarrollo por defecto. Las dependencias compatibles siguen los tiers del build:

| Composer update con | Ejecutable con | Tier |
|---|---|---|
| `php7.4 tools/composer update` | PHP 7.4, 8.0 | `builds/php7.4/` |
| `php8.1 tools/composer update` | PHP 8.1, 8.2, 8.3, 8.4, 8.5 | `builds/` |

Para probar con otra versión, primero actualizar dependencias con el `composer update` correspondiente al tier.

## Comandos de referencia

```bash
# Tests
php7.4 vendor/bin/phpunit --order-by random      # Suite completa, en un proceso y en orden aleatorio
php7.4 alfil job paratest --format=json          # La misma en paralelo: lo que lanzan los flows qa y ci-tests
php7.4 vendor/bin/phpunit tests/Unit              # Solo unitarios
php7.4 vendor/bin/phpunit --group git             # Tests de git (excluidos por defecto)
php7.4 vendor/bin/phpunit --group release         # Tests de release (requieren .phar)

# QA (v3 — usa qa/alfil.php con formato hooks/flows/jobs)
php7.4 alfil flow qa --format=json       # Flow completo de QA
php7.4 alfil job phpstan_src --format=json  # Job individual

# Build
php7.4 alfil app:pre-build php
php7.4 alfil app:build
```

Grupos de test excluidos por defecto: `@group release` (necesita el `.phar`), `@group git` (solo en CI: un test de git sin su sandbox trabajaría sobre este repositorio) y `@group ci-features` (matriz de runners). Se excluye por requisito, no por lentitud.

### Invocación por Claude — siempre `--format=json`

**Regla obligatoria**: cuando Claude ejecuta `alfil flow`, `alfil job`, `alfil conf:check`, etc. como parte de una tarea (no para probar el output humano), usar **siempre** `--format=json` y parsear la respuesta.

Los comandos de **diagnóstico** (`conf:check`, `status`, `system:info`) también aceptan `--format=text|json`. Su payload tiene **schema propio por comando** con su propio `version` (hoy `2` en `conf:check` y `system:info`, `1` en `status`), distinto del JSON v2 de los comandos de ejecución: `conf:check` → `{version, valid, file{path,localPath}, options, hooks, flows, jobs[{name, command, status, issues[]}], errors[], warnings[], deprecations[]}`; `status` → `{version, hooksPath{configured,value,directory,legacy}, events[{event, status, executable, targets[]}]}`; `system:info` → `{version, cpus, processes, memory{totalMb,availableMb,perProcessMb,largestJobMb}, warning}`. Un `--format` inválido avisa por stderr y cae a `text` (mismo comportamiento que `flow`).

El bloque `options` de `conf:check` expone **todo el set de opciones de ejecución** con forma estable: `{processes, failFast, mainBranch, fastBranchFallback, executablePrefix, reports, timeBudget, memoryBudget, allocator, stats, historySize, mergeFiles}`. Los dos budgets se serializan **simétricamente**: `null` cuando no están declarados, u objeto (`timeBudget{warnAfter,failAfter}`, `memoryBudget{warnAbove,failAbove}`) cuando sí. **Config v2 (`Options`/`Tools`):** no se parsea; el payload es la forma de error (`valid: false`, mensaje en `errors[0]`, sin bloques v3) con exit 1.

Razones:
- **stdout limpio y parseable** — sin ANSI, sin barras de progreso, sin mensajes `⏩` mezclados.
- **stderr silencioso sin TTY** — el progreso solo aparece cuando hay un terminal interactivo o con `-v`. Ejecutado desde Claude, CI o un pipe, stderr está vacío por defecto. No hace falta `2>/dev/null`.
- **Output determinista** — estructura fija `{version, flow, success, totalTime, executionMode, passed, failed, skipped, jobs[{name, type, success, exitCode, output, command, paths, skipped, skipReason}]}`.
- **Extracción directa** — filtrar jobs fallidos (`jq '.jobs[] | select(.success == false)'`) en lugar de parsear bloques coloreados.

Para leer el envelope hay un script en el repo, `.claude/scripts/flow-json.php`. Úsalo
en lugar de escribir el parseo a mano: es la misma lectura una y otra vez, y el snippet
inline ha sido fuente recurrente de errores de comillas dentro de zsh.

```bash
# Veredicto en una línea: "8/8 passed, 0 skipped in 11.06s [full]" + los KO
php7.4 alfil flow qa --format=json | php8.4 .claude/scripts/flow-json.php

# Jobs fallidos con su exitCode y las primeras líneas de su salida
php7.4 alfil flow qa --format=json | php8.4 .claude/scripts/flow-json.php --failed

# Comandos generados (para --dry-run)
php7.4 alfil flow qa --dry-run --format=json | php8.4 .claude/scripts/flow-json.php --commands

# Un campo suelto, con notación de puntos
php7.4 alfil flow qa --format=json | php8.4 .claude/scripts/flow-json.php --field=jobs.0.command
```

El script nunca replica el exit code del flow: **mídelo en el propio comando, no tras el
pipe**, o estarás leyendo el del último eslabón.

**Forzar progreso en CI o pipelines largos**: añadir `--show-progress` — el handler emite `OK/KO jobname [n/m]` en stderr aunque no haya TTY. stdout sigue siendo JSON limpio.

**Excepción**: la skill `qa-tester` ejecuta los comandos sin `--format=json` porque su cometido es precisamente validar el output humano (colores, progreso, dashboard TTY).

**Pasar args al tool subyacente**: `alfil job` acepta el separador POSIX `--`; todo lo que va después se concatena al comando generado. Usar esto en lugar de invocar `vendor/bin/<tool>` directamente para iterar sobre un subconjunto:

```bash
# Correcto — respeta config del proyecto (--log-junit, --colors)
php7.4 alfil job "Phpunit" --format=json -- --filter=MyTest
php7.4 alfil job "Phpunit" --format=json -- --group=slow --stop-on-failure

# Evitar — rompe la config
php7.4 vendor/bin/phpunit --filter=MyTest
```

`alfil flow` **no** soporta `--` (no tiene sentido aplicar args específicos a todos los jobs del flow).

## Arquitectura (orientación)

### Flujo de ejecución

```
CLI (FlowCommand / FlowsCommand / JobCommand / HookRunCommand)
  → FlowRunner / FlowsRunner / JobRunner / HookRunner
    → ConfigurationParser → FlowPreparer → FlowExecutor (ProcessPool) → Job::buildCommand()
```

1. El comando construye un `*RunRequest` con los flags y la config y delega en su Runner.
2. `ConfigurationParser` localiza `alfil.php` (`.alfil/` desde 4.1, luego raíz, luego `qa/`; después `githooks.php` como fallback deprecado; o `--config`), aplica el `.local.php` emparejado por nombre y valida. Una config v2 (`Options`/`Tools`) o YAML lanza `UnsupportedConfigurationFormatException` (solo v3 en PHP desde 4.0).
3. `FlowPreparer` resuelve el flow, la cascada de options, el grafo `needs` y la admisión de ficheros → `FlowPlan`.
4. `FlowExecutor` ejecuta el plan, secuencial o en `ProcessPool` con budget de threads/memoria.
5. Cada job (`src/Jobs/*Job.php`, instanciado por `JobRegistry`) construye su comando shell en `buildCommand()`.

### Estructura de directorios

| Directorio | Contenido |
|---|---|
| `app/Commands/` | Comandos artisan (capa CLI) |
| `src/Configuration/` | Parser, validación y modelos de config (`ConfigurationParser`, `JobConfiguration`, `OptionsConfiguration`, excepciones) |
| `src/Jobs/` | Un `*Job.php` por tipo de job + `JobRegistry` |
| `src/Execution/` | Runners, `FlowPreparer`, `FlowExecutor`, `ProcessPool`, budgets, resolvers de input |
| `src/Hooks/` | Instalación, inspección y ejecución de hooks (`HookInstaller`, `HookRunner`) |
| `src/Output/` | Formatters (text/json/junit/sarif/codeclimate), diagnóstico, stats |
| `src/History/` | Historial de runs para `profile` |
| `tests/Unit/`, `Integration/`, `System/` | Tests por nivel (`System/Release` requiere el `.phar`) |

### Formato de configuración

```php
// alfil.php
return [
    'hooks' => ['pre-commit' => ['qa']],
    'flows' => [
        'options' => ['processes' => 8],
        'qa'      => ['jobs' => ['phpstan_src', 'phpcs_src']],
    ],
    'jobs' => [
        'phpstan_src' => ['type' => 'phpstan', 'config' => 'qa/phpstan.neon', 'paths' => ['src']],
        'phpcs_src'   => ['type' => 'phpcs', 'standard' => 'PSR12', 'paths' => ['src']],
    ],
];
```

## Restricciones técnicas

- **PHP >=7.4** como mínimo. El `.phar` se compila en 2 binarios: `builds/php7.4/` (7.4, 8.0), `builds/` (8.1+). Si tocas `Build.php` o `ComposerUpdater.php`, consulta la skill `ci-pipeline`. Los hooks de hookify verifican automáticamente la compatibilidad de syntax.
- **Sin dependencias runtime en `require`.** Todas las dependencias están en `require-dev` por diseño — el `.phar` las embebe en compilación. Si necesitas añadir una dependencia, va en `require-dev`. Nunca en `require` salvo que se hable explícitamente con el usuario.
- **Dirección de dependencias:** `src/` nunca importa de `app/` (hook de hookify lo bloquea).
- **`declare(strict_types=1)`** obligatorio en `src/` (hook de hookify lo verifica).
- **`JobRegistry`** — mapa tipo → clase de job; `JobConfiguration::fromArray()` valida el `type` contra él.
- **PHPStan nivel 8**, PSR-12, PHPMD completo — ejecutados via `php7.4 alfil flow qa`.
- **Implementación mínima, sin especular.** Escribe solo el código que resuelve lo pedido. Nada de features, parámetros, flags de config o abstracciones "por si acaso" que no estén en el requisito. No introduzcas capas de indirección, interfaces o puntos de extensión hasta que haya un segundo caso real que los justifique — en una CLI distribuida como `.phar`, cada abstracción prematura es superficie que hay que mantener, testear y compilar sin demanda que la respalde.

## Skills disponibles

| Tarea | Skill |
|---|---|
| Añadir una nueva QA tool | `.claude/skills/add-tool/` |
| Crear/modificar un comando artisan | `.claude/skills/add-command/` |
| Modificar CI/CD o build del .phar | `.claude/skills/ci-pipeline/` |
| Crear tests para una feature | `.claude/skills/php-test-creator/` |
| QA antes de commit (phpmd, phpstan, tests) | `.claude/skills/qa-workflow/` |
| Testing funcional del CLI | `.claude/skills/qa-tester/` |
| Documentación externa (MkDocs) | `.claude/skills/docs/` |
| Analizar informe de Infection (mutants escaped) | `.claude/skills/mutation-analyzer/` |
| Generar release notes (CHANGELOG-X.Y.Z.md) al cerrar un release | `.claude/skills/release-changelog/` |
| Gestionar el kanban del backlog (añadir/mover/cerrar cards) | `.claude/skills/kanban-manage/` |

Consulta la skill correspondiente antes de empezar una tarea que encaje en estas categorías.

## Backlog

Las ideas pendientes (bugs, features) se gestionan en el kanban local `.kanban-tasks/.kanban` (extensión `harehare.portable-kanban` de VSCode). **Todo `.kanban-tasks/` está fuera de git** — el `.kanban`, los `.md` de detalle (`docs/<ID>-<slug>.md`) y las plantillas (`templates/`) son local-only por diseño. La gestión operativa (añadir/mover/cerrar cards, contadores de IDs, catálogo de labels) está en la skill `kanban-manage`.

**Columnas**: `Ideas` (sin triar) → `Backlog` (triada, con versión target) → `To Do` (cycle activo) → `Doing` (WIP) → `Done` (transitoria, se vacía al cierre de release).

**Convención de título**: `BUG-N · descripción corta` para bugs, `FEAT-N · descripción corta` para features. Versión y prioridad se codifican en labels del kanban, no en el título. Las cards pequeñas (chores, refactors, docs) pueden ir sin ID — solo título.

**Plantillas** en `.kanban-tasks/templates/`: `feature.md` (caso de uso, propuesta, decisiones, AC, plan, out of scope) y `bug.md` (síntoma, reproducción, alcance, tests, AC). Cada `.md` lleva front matter con `id`, `tipo`, `prioridad`, `version`, `area`, `score`, `coste`, `created`.

**Cierre de release**: tras publicar v3.X.Y, mover lo relevante al changelog y borrar las cards de `Done` con esa versión + sus `.md` (con margen de unos días). El `.kanban` no acumula histórico — la fuente de verdad post-release es `docs/changelog.md`.
