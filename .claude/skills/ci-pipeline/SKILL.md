---
name: ci-pipeline
description: >
  Guía para modificar los workflows de GitHub Actions y el proceso de build del proyecto GitHooks.
  Usa esta skill cuando el usuario quiera modificar CI, cambiar versiones de PHP en la matriz,
  añadir/quitar jobs, modificar el release pipeline, tocar el build del .phar, o cuando mencione
  "GitHub Actions", "workflow", "CI", "pipeline", "build", "release", "matriz de PHP",
  "phar", "deploy", "artefacto". También cuando se toquen ficheros en .github/workflows/,
  box.json, o los comandos PreBuildCommand/BuildCommand.
---

# CI Pipeline y Build de Alfil

El proyecto tiene 7 workflows de GitHub Actions y un proceso de build del `.phar` en dos tiers.

## Mapa de workflows

```
Push / PR (no rc**) ──┬── ci.yml            QA + tests (Linux, PHP 7.4 / 8.1 / 8.5; Windows 8.5)
                      └── ci-macos.yml      Sampler de memoria en macOS (solo si cambian sus paths)

Push a rama rc** ─────┬── release.yml       Build .phar → Test release → Commit builds
                      └── ci-features.yml   E2E cross-OS de fast-branch y budgets

Domingo 04:00 UTC ────── schedule-ci.yml    coverage + infection + phpmetrics
Push a master (docs/) ── docs.yml           mkdocs gh-deploy
Manual ───────────────── sarif-contract.yml Contrato SARIF contra GitHub Code Scanning
```

`release.yml` también se dispara en `pull_request` (salvo hacia master). `ci-features.yml` admite
`workflow_dispatch`.

## ci.yml — QA y tests

Un solo job con una matriz `include`; cada fila fija el comando en el campo `cmd`, así que los
steps son idénticos en todas:

| Fila | PHP | `cmd` | Qué ejecuta |
|---|---|---|---|
| QA + Tests | 7.4 | `flow qa` | phpcbf, phpstan, parallel-lint, phpmd, phpcpd, phpcs, paratest, composer-audit |
| Tests | 8.1 | `flow ci-tests` | `paratest` (la suite, en paralelo) + `phpunit-git` |
| Tests | 8.5 | `flow ci-tests` | lo mismo |
| Tests (Windows) | 8.5 | `job phpunit-windows` | solo `--testsuite Unit`; `phpunit` con `executable-prefix: php` |

El análisis estático no depende del runtime, por eso solo corre en 7.4. Consecuencia: el grupo
`git` **solo se ejecuta en 8.1 y 8.5**.

El job `paratest` reserva `cores: 6` del presupuesto del flow; sin esa clave el reparto le deja
`--processes=1` en `qa` (ocho jobs para diez núcleos). El job `phpunit` sigue existiendo, en un
solo proceso: para `alfil job phpunit -- --filter=...` y como base de `phpunit-git` y
`phpunit-windows`.

Steps: checkout (`fetch-depth: 0`) → setup-php (sin `tools:`, `coverage: none`) → caché de
composer y de `tools/tmp/resultCache.php` → `tools/composer install` → `php alfil <cmd> --show-progress`.

Puntos a respetar:

- **No se instalan QA tools globales.** Todo sale de `vendor/bin` tras `composer install`. Añadir
  un job a `qa/alfil.php` basta para que corra en CI.
- **`COMPOSER_AUTH: '{}'` + borrado de `auth.json`** antes de instalar: `setup-php` escribe un token
  que a veces llega malformado y rompe composer. Las dependencias son públicas.
- **Windows** (desde 4.2) ejecuta solo `tests/Unit`: los tests de sistema usan jobs que son
  scripts de `sh` y se quedan en Linux. Un test unitario que solo tiene sentido en POSIX lleva
  `@requires OS Linux|Darwin` con su motivo en el docblock; para comparar rutas o salida,
  `assertSamePath()`, `slashed()` y `lf()` de `Tests\Support\PortablePathsTrait` (ya en
  `UnitTestCase`). Si la fila falla, sube `junit.xml` como artefacto `junit-windows`: el log de
  Windows no muestra la salida de phpunit.
- **Tests solo-Windows**: `tests/Unit/Windows/*OnWindowsTest.php` llevan `@requires OS WIN` y se
  saltan en Linux y macOS. Toda rama `Platform::isWindows()` de `src/` y toda llamada que el
  sistema resuelve de otra forma (shell, rutas, procesos, permisos) tiene ahí una fila; la tabla
  está en `tests/Unit/Windows/factors-windows.md`. `CliOnWindowsTest` lanza el `alfil` real como
  subproceso: es la única cobertura de `app/Commands` en Windows. Se escriben a ciegas (no hay
  Windows en local): antes de subir, pasarlos en Linux cambiando un momento el `@requires` para
  cazar errores del propio test.

### Tareas comunes

**Añadir una versión de PHP:** una entrada más en `matrix.include` con su `label` y su `cmd`.

**Añadir un grupo de tests a CI:** crear el job en `qa/alfil.php` (`'extends' => 'phpunit'` +
`'group' => '...'`) y añadirlo al flow `ci-tests`. El workflow no se toca.

## ci-macos.yml y ci-features.yml

| Workflow | Disparo | Matriz | Comando |
|---|---|---|---|
| `ci-macos.yml` | push/PR que toque `src/Execution/Memory/**`, `FlowMemoryHandler.php`, sus tests o el propio workflow | macOS · PHP 7.4, 8.5 | `phpunit --group macos` |
| `ci-features.yml` | push a `rc**`, `workflow_dispatch` | Linux 7.4/8.5 · Windows 7.4/8.5 · macOS 8.5 | `phpunit --group ci-features --no-coverage` |

Los minutos de macOS cuestan ~10× los de Linux: por eso uno va filtrado por paths y el otro fija
macOS a una sola versión de PHP. Si se apunta `ci-features.yml` a una rama de tarea para iterar,
**revertirlo a `rc**` antes del merge**.

## Flujo de release — paso a paso

### 1. Crear rama `rc-X.Y.Z`

El nombre es **obligatorio** con formato semver: `BuildCommand::validatesBranchName()` valida con
`/^rc-\d+\.\d+\.\d+$/` y el build sale con error si no cumple. La versión se extrae del nombre de
la rama (`extractVersionFromBranchName()`) y se incrusta en el `.phar`.

### 2. Preparar release tests

- Cada feature nueva y cada fix de código distribuido tiene su test en `tests/System/Release/`
  (patrones en `php-test-creator/references/release-tests.md`).
- `NewVersionTest` no necesita cambios: saca la versión de la rama.

### 3. Push a la rama rc

Dispara `release.yml`:

```
build_rc   (PHP 7.4, 8.1)                         compila un .phar por tier
    ↓ artefactos alfil-7.4.tar / alfil-8.1.tar
test_rc    (Linux 7.4, 8.0, 8.5 · macOS 8.5)      smoke del binario + phpunit --group release
    ↓
commit_rc  (PHP 7.4)                              commitea los binarios en la rama rc
```

### 4. Verificar CI

Si `test_rc` falla, corregir y volver a pushear: los artefactos se regeneran en cada push.

### 5. Merge a master

`master` es la versión publicada, no un trunk. **Revertir cualquier trigger temporal** añadido a
los workflows antes de fusionar.

## release.yml — detalle de los jobs

### build_rc

Para cada PHP de la matriz (7.4, 8.1):

1. `tools/composer install`
2. `php alfil app:pre-build php` — retira las dependencias dev
3. `php alfil app:build` — compila con `tools/box` y genera el `.tar` (PharData, conserva permisos)
4. Sube el artefacto `alfil-{php-version}.tar`

Box va vendorizado en `tools/box` (3.16): no hay step de instalación.

### test_rc

Las versiones cruzan los dos tiers: 7.4 y 8.0 prueban `builds/php7.4/`, 8.5 prueba `builds/`.

1. setup-php con `tools: phpcs, phpcbf, phpmd, phpstan, parallel-Lint, phpcpd` — las invoca el
   `.phar` como subprocesos en los release tests que usan tools reales. phpunit y psalm salen de
   `vendor/bin`.
2. `tools/composer install` (hace falta phpunit para lanzar los tests). Con el Composer fijado en
   el repo, igual que `build_rc`: el del runner cambia de versión sin avisar y puede rechazar un
   conjunto de dependencias que el job de build acaba de resolver.
3. Descarga los artefactos y `php alfil app:extract-build`
4. **Smoke del binario**: `php <phar> --version`, `--help` y `system:info` sobre el tier que toca.
   Cubre el arranque del `.phar`, que `--group release` no ejercita por sí solo.
5. `vendor/bin/phpunit --group release` (en macOS: `--group release,release-macos`)

### commit_rc

1. `rm builds/alfil builds/php7.4/alfil`
2. Descarga los artefactos y `php alfil app:extract-build --all`
3. Extrae la versión del nombre de la rama (`rc-X.Y.Z` → `X.Y.Z`)
4. `git config --unset core.hooksPath` para que el commit del runner no dispare el pre-commit
5. Commit de `builds/alfil` y `builds/php7.4/alfil`:
   `Release Candidate: X.Y.Z - Build: <fecha>`

### Tareas comunes

**Añadir una tool a los release tests:** en `test_rc`, step `Install PHP`:

```yaml
tools: phpcs, phpcbf, phpmd, phpstan, parallel-Lint, phpcpd, nuevatool
```

**Cambiar versiones de PHP:**

```yaml
# build_rc — una versión de compilación por tier
php-versions: ['7.4', '8.1']
# test_rc — matrix.include; mantener al menos una versión por tier
```

**Añadir un tier:**

1. Añadir la versión a las matrices de `build_rc` y `test_rc`
2. `src/Build/Build.php`: `ALL_BUILDS`, `setBuildPath()`, `getTarName()`
3. `commit_rc`: el nuevo path en el `rm` y en `files` del commit
4. El `case` del smoke test de `test_rc`, que elige el `.phar` por versión
5. Crear `builds/phpX.Y/` con un placeholder

## Release tests — infraestructura

| Fichero | Rol |
|---|---|
| `tests/ReleaseTestCase.php` | Base class: copia el binario del tier a la carpeta del proceso (`testsDir/release/alfil`), la crea/limpia, restaura los hooks del proyecto |
| `tests/Utils/ConfigurationFileBuilder.php` | Genera configs hooks/flows/jobs para los fixtures |
| `tests/Utils/PhpFileBuilder.php` | Genera ficheros PHP con o sin errores para una tool concreta |
| `tests/Utils/Traits/GitSandboxTrait.php` | Repo git desechable en `/tmp` para tests que tocan el índice |
| `tests/System/Release/NewVersionTest.php` | La versión del `.phar` coincide con la de la rama |
| `tests/System/Release/*ReleaseTest.php` | Un fichero por feature |

Cómo escribirlos: `php-test-creator/references/release-tests.md`.

### Pitfalls

| Problema | Causa | Solución |
|---|---|---|
| Un release test no se ejecuta nunca | La clase lleva `@group release` y otro grupo excluido (`git`…) | Dejar solo `@group release`; para git usar `GitSandboxTrait` |
| `NewVersionTest` falla en local | La rama actual no es `rc-X.Y.Z` | Esperado fuera de una rama rc |
| `sh: /bin/true: No such file or directory` en macOS | Fixture con ruta absoluta | Usar `true` a secas en los scripts de los jobs `custom` |
| `app:build` dice «Build failed: rename(...alfil.phar...)» | Box falló; `compile()` no muestra su salida | Relanzar con `-vvv` para ver el error real de Box |
| El build no genera `.phar` tras añadir un directorio con autoload | Falta en `directories` de `box.json` | Añadirlo (ver "box.json") |
| Parse errors raros al lanzar el `.phar` o `vendor/bin/*` | Se ejecutan por shebang con el `php` por defecto, no con el que lanza phpunit | Comprobar `php -v` frente al tier del binario |

## schedule-ci.yml — métricas semanales

```
code_coverage (phpunit + cobertura)
    ↓
infection (mutation testing)  ←─┐
phpMetrics                    ←─┘ en paralelo
    ↓
reports (agrega artefactos)
```

Domingos, PHP 8.5. Normalmente no hay que tocarlo.

## Proceso de build del .phar

### Comandos

```bash
php7.4 alfil app:pre-build php7.4   # retira deps dev; el argumento es el PHP que ejecuta tools/composer
php7.4 alfil app:build              # compila con tools/box (exige rama rc-X.Y.Z)
```

El PHP que ejecuta `app:build` decide el tier: 7.4/8.0 → `builds/php7.4/`, 8.1+ → `builds/`.
Sin argumento, `app:pre-build` usa `php7.4`.

### PreBuildCommand

`app/Commands/PreBuildCommand.php` hace `composer remove --dev` de los paquetes de
`DEV_DEPENDENCIES` y después `composer update`. Toda QA tool o librería de test nueva en
`require-dev` tiene que entrar en esa lista; si no, acaba embebida en el `.phar`.

**Efecto secundario:** reescribe `composer.json` y deja `vendor/` sin dependencias dev (sin phpunit,
phpstan…). Restaurar después del build:

```bash
git show HEAD:composer.json > composer.json
php7.4 tools/composer update        # 'install' no devuelve las dev
```

### BuildCommand

`app/Commands/Zero/BuildCommand.php` — `prepare()` → `compile()` → `tarBuild()` → `clear()`.

- **prepare()**: extrae la versión de la rama, modifica `config/app.php` y `box.json` temporalmente
- **compile()**: `tools/box compile` (no comprueba el exit code de Box)
- **tarBuild()**: crea el `.tar` con PharData conservando el permiso de ejecución
- **clear()**: restaura `config/app.php` y `box.json`

### box.json

```json
{
  "directories": ["app", "bootstrap", "compat", "config", "src", "vendor"],
  "files": ["composer.json"],
  "chmod": "0755",
  "compression": "GZ",
  "compactors": ["KevinGH\\Box\\Compactor\\Php", "KevinGH\\Box\\Compactor\\Json"],
  "exclude-composer-files": false,
  "check-requirements": false,
  "exclude-dev-files": false
}
```

`check-requirements: false` deja fuera del `.phar` el «requirements checker» de Box. Con `-vv` o
`-vvv` escribía su informe en **stdout** antes de que arrancara Alfil, y `--format=json -vv` dejaba
de ser un JSON. No protegía de nada: su única regla (`php >= 7.4`) es la misma en los dos tiers,
así que el binario 8.1+ pasaba la comprobación en PHP 7.4 y moría después con un parse error.

Box copia solo los `directories` a un temporal y ejecuta ahí `composer dump-autoload`. **Cualquier
directorio nuevo con autoload tiene que estar en `directories`**, o el classmap no lo encuentra y
el build no genera `.phar`.

### Build paths por versión PHP

`src/Build/Build.php` (constante `ALL_BUILDS`, `setBuildPath()`, `getTarName()`):

- PHP 7.4 – 8.0: `builds/php7.4/alfil` → `alfil-7.4.tar`
- PHP ≥ 8.1: `builds/alfil` → `alfil-8.1.tar`

Los dos binarios están **trackeados en git** y los commitea CI. Un `.phar` compilado en local
sirve para validar release tests y no se commitea nunca.

## Probar release tests en local

El pre-build deja el checkout sin dependencias dev durante un par de minutos: **avisar al usuario
antes de lanzarlo** en una sesión interactiva.

```bash
# En una rama rc-X.Y.Z (app:build la exige)
php7.4 alfil app:pre-build php7.4
php7.4 alfil app:build                         # → builds/php7.4/alfil

# Restaurar las deps dev ANTES de cualquier commit
git show HEAD:composer.json > composer.json
php7.4 tools/composer update

php7.4 vendor/bin/phpunit --group release

# Dejar el árbol limpio: el binario está trackeado
git show HEAD:builds/php7.4/alfil > builds/php7.4/alfil
```

El orden importa: con `vendor/` sin deps dev, el hook pre-commit lanza el flow QA y todas las tools
dan KO (`vendor/bin/*: not found`). No saltarse el gate con `--no-verify`; restaurar primero.

Para no tocar el `vendor/` del checkout, compilar en un worktree aparte (`git worktree add <dir>
rc-X.Y.Z`, copiar `vendor/`, pre-build y build allí) y traer solo `builds/php7.4/alfil`.

## Grupos de test y su relación con CI

`phpunit.xml` excluye por defecto `release`, `git` y `ci-features`: por requisito de entorno, no
por lentitud.

| Grupo | Excluido por defecto | Se ejecuta en | Propósito |
|---|---|---|---|
| (sin grupo) | No | `ci.yml` (todas las filas; en Windows, solo `tests/Unit`) | Suite estándar |
| `git` | Sí | `ci.yml` 8.1 y 8.5, job `phpunit-git` | Git real en sandbox; fuera del pre-commit para que ningún test de git pueda tocar el repositorio de trabajo |
| `release` | Sí | `release.yml` (`test_rc`) | Tests contra el `.phar` |
| `release-macos` | No (se auto-salta fuera de Darwin) | `release.yml`, pata macOS | Regresiones específicas de Darwin |
| `ci-features` | Sí | `ci-features.yml` | E2E cross-OS con el binario de desarrollo |
| `macos` | No (se auto-salta fuera de Darwin) | `ci-macos.yml` | Sampler de RSS en macOS |

`--group X` levanta la exclusión solo de X; para dos grupos, `--group a,b`.

## Checklist

- [ ] El workflow modificado tiene sintaxis YAML válida
- [ ] Las versiones PHP de la matriz cubren el rango soportado (7.4+) y los dos tiers
- [ ] `fail-fast: false` en las estrategias de matriz
- [ ] Si un release test ejecuta una tool real nueva: está en `tools:` de `test_rc`
- [ ] Si se añade una dependencia dev: está en `PreBuildCommand::DEV_DEPENDENCIES`
- [ ] Si se añade un directorio con autoload: está en `directories` de `box.json`
- [ ] Si se añade un tier o versión: `Build::ALL_BUILDS`, `setBuildPath()`, `getTarName()`, `commit_rc` y el smoke de `test_rc`
- [ ] Si se modifican release tests: probados con un build fresco en local
- [ ] Triggers temporales de workflows revertidos antes del merge
- [ ] `testsDir/.gitignore` sigue trackeado en git (ignora las carpetas de los procesos y `testsDir/failed/`)
- [ ] Dependencias multi-versión con `||` en `composer.json` si un solo major no cubre los dos tiers

## Permisos necesarios

### Lectura de ficheros
- `.github/workflows/` — los 7 workflows
- `box.json` — configuración del build del `.phar`
- `app/Commands/Zero/BuildCommand.php` — comando de build
- `app/Commands/PreBuildCommand.php` — preparación pre-build
- `app/Commands/ExtractBuildCommand.php` — extracción de artefactos
- `src/Build/Build.php` — rutas y tiers de build
- `composer.json` — dependencias y versiones PHP
- `qa/alfil.php` — flows `qa` y `ci-tests` que ejecuta `ci.yml`
- `builds/` — binarios trackeados
- `tests/ReleaseTestCase.php` y `tests/System/Release/` — release tests

### Escritura de ficheros
- `.github/workflows/*.yml`
- `box.json`
- `app/Commands/Zero/BuildCommand.php` — si cambia el proceso de build
- `app/Commands/PreBuildCommand.php` — si cambian las dependencias dev
- `src/Build/Build.php` — si cambian tiers o rutas
- `qa/alfil.php` — si cambian los jobs que corre CI
- `tests/System/Release/*.php`

### Comandos Bash
- `php7.4 alfil app:pre-build php7.4` — pre-build (avisar antes: rompe `vendor/` dev)
- `php7.4 alfil app:build` — build del `.phar`
- `php7.4 vendor/bin/phpunit --order-by random` — tests completos
- `php7.4 vendor/bin/phpunit --group release` — release tests
- `php7.4 alfil flow qa --format=json` — QA completo
- `git add` / `git commit` — solo si el usuario lo pide

### Agentes
- **Explore** — para investigar la estructura de workflows y la matriz de versiones PHP
