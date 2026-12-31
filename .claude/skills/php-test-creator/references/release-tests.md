# Release Tests — Guía de patrones

## Propósito

Los release tests ejecutan el **`.phar` compilado**, no el código fuente. Responden a una sola
pregunta: ¿el artefacto que se distribuye hace lo que promete?

Dos casos los hacen obligatorios:

- **Feature nueva visible desde el CLI** → al menos un happy path contra el binario.
- **Fix de un bug en código que va dentro del `.phar`** → al menos un test que **falle si el fix
  no está embebido**. Sin él, la suite puede estar verde con un `.phar` que no lleva el cambio
  (build olvidado, directorio fuera de `box.json`, dependencia retirada en el pre-build).

## Base class

```php
use Tests\ReleaseTestCase;

/**
 * @group release
 */
class MyFeatureReleaseTest extends ReleaseTestCase
```

`ReleaseTestCase` extiende `PHPUnit\Framework\TestCase` (sin container). En `setUp()`:

- crea la carpeta del proceso (`FileSystemTrait`; `self::TESTS_PATH`, que con `--group release`
  es `testsDir/release`: ver `system-tests.md`);
- copia a esa carpeta el binario del tier del PHP con el que corre phpunit
  (`builds/php7.4/alfil` en 7.4/8.0, `builds/alfil` en 8.1+) → `$this->alfil`;
- prepara `$this->configurationFileBuilder` (raíz en esa carpeta) y `$this->phpFileBuilder`;
- silencia la salida del test; lo que imprime el binario se lee con `$this->getActualOutput()`.

En `tearDown()` borra la carpeta (si el test falló la mueve a `testsDir/failed/`, sin la copia
del binario), elimina `alfil.php` / `githooks.php` de la raíz, y restaura
los hooks del propio proyecto (`core.hooksPath`, scripts de `.alfil/hooks/`) y su `.gitignore`,
porque los tests de `hook`, `hook:clean` y `conf:init` operan sobre el repo real.

No tiene helpers de aserción propios: se asevera sobre el exit code, la salida y los ficheros
que deja el binario.

## Patrón de test

```php
<?php

declare(strict_types=1);

namespace Tests\System\Release;

use Tests\ReleaseTestCase;

/**
 * @group release
 */
class MyFeatureReleaseTest extends ReleaseTestCase
{
    private string $configPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configPath = self::TESTS_PATH . '/githooks.php';
        $this->configurationFileBuilder->enableV3Mode();
    }

    /** @test */
    public function it_excludes_jobs_via_cli(): void
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['pass_job', 'fail_job']]])
            ->setV3Jobs([
                'pass_job' => ['type' => 'custom', 'script' => 'echo pass'],
                'fail_job' => ['type' => 'custom', 'script' => 'echo fail && exit 1'],
            ]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil flow qa --exclude-jobs=fail_job --config=$this->configPath", $exitCode);

        $this->assertSame(0, $exitCode);
    }
}
```

La config se escribe en la carpeta del proceso (`self::TESTS_PATH`) y se pasa con `--config`. Escribirla en la raíz del proyecto
solo tiene sentido cuando el test trata del lookup sin `--config`; ahí compite con `qa/alfil.php`
del propio repo, que gana a un `githooks.php` en la raíz.

## Capturar la salida

| Qué se quiere leer | Invocación |
|---|---|
| stdout (texto humano) | `passthru("$this->alfil … ", $exitCode)` + `$this->getActualOutput()` |
| stdout + stderr (errores de invocación, progreso) | añadir `2>&1` |
| JSON / JUnit / SARIF limpio | añadir `2>/dev/null` y decodificar `getActualOutput()` |
| solo efectos en disco (reports, hooks) | `shell_exec("$this->alfil … 2>/dev/null")` y aseverar sobre el fichero |

```php
passthru("$this->alfil job phpcs_src --format=json --config=$this->configPath 2>/dev/null", $exitCode);

$decoded = json_decode($this->getActualOutput(), true);
$this->assertIsArray($decoded);
$this->assertSame('phpcs_src', $decoded['jobs'][0]['name']);
```

## Jobs: `custom` por defecto, tool real cuando el test trata de ella

La mayoría de features (flags, formatos, modos, admisión) se prueban con jobs `custom` y scripts
triviales (`true`, `echo x && exit 1`): no dependen de qué tools haya instaladas.

Cuando lo que se verifica es la integración con una tool (parser de salida, formato
estructurado, tolerancia a input vacío), el job es del type real y el fichero analizado sale de
`PhpFileBuilder`:

```php
$srcDir = self::TESTS_PATH . '/src';
file_put_contents("$srcDir/Bad.php", $this->phpFileBuilder->buildWithErrors([PhpFileBuilder::PHPSTAN]));

$this->configurationFileBuilder
    ->setV3Flows(['qa' => ['jobs' => ['phpstan_src']]])
    ->setV3Jobs(['phpstan_src' => ['type' => 'phpstan', 'level' => 0, 'paths' => [$srcDir]]]);
```

En CI, `test_rc` instala `phpcs, phpcbf, phpmd, phpstan, parallel-lint, phpcpd` de forma global;
phpunit y psalm salen de `vendor/bin`. Una tool fuera de esa lista hay que añadirla al workflow
(skill `ci-pipeline`).

Usar `true`, no `/bin/true`: en macOS `/bin/true` no existe y la suite corre también allí.

## Aislamiento: el binario escribe relativo al CWD

El CWD de un release test es la raíz del proyecto. Un `flow` con historial deja `.alfil/history/`
en el repo real, y los comandos de hooks tocan `core.hooksPath`.

- Para cualquier test que haga `git add`, commits o dependa del estado del working tree: usar
  `GitSandboxTrait` (repo desechable en `/tmp` + `chdir`). Guardar antes la ruta absoluta del
  binario, porque el sandbox cambia el CWD:

```php
use GitSandboxTrait;

protected function setUp(): void
{
    parent::setUp();
    $this->binary = (string) realpath($this->alfil);
    $this->setUpGitSandbox();
}

protected function tearDown(): void
{
    $this->tearDownGitSandbox();
    parent::tearDown();
}
```

- Los tests de `hook` / `hook:clean` / `conf:init` sí actúan sobre el repo; `ReleaseTestCase`
  restaura lo que tocan. No añadir limpieza propia que compita con esa.

## Grupos

- **`@group release` a nivel de clase, y ningún otro grupo excluido.** `phpunit.xml` excluye
  `release`, `git`, `ci-features` e `integration`, y `--group release` levanta solo la exclusión
  de `release`. Una clase con `@group release` + `@group git` no corre nunca, ni en local ni en
  CI. Un test con sandbox git no necesita `@group git`: ese grupo es para los que tocan el repo
  del proyecto.
- **`@group release-macos`** solo para regresiones específicas de Darwin (`MacOsReleaseTest`); la
  pata macOS de `test_rc` lanza `--group release,release-macos`.

## Ejecución

```bash
php7.4 vendor/bin/phpunit --group release                                  # todos
php7.4 vendor/bin/phpunit --group release --filter=MyFeatureReleaseTest    # uno
```

Requieren un `.phar` compilado con el código actual en `builds/` (ver "Probar release tests en
local" en la skill `ci-pipeline`). Con un binario antiguo, un test nuevo falla porque la feature
no está: eso es el test haciendo su trabajo, no un bug.

`NewVersionTest` saca la versión esperada del nombre de la rama, así que solo pasa en `rc-X.Y.Z`.

En CI corren en `release.yml` (`test_rc`), en cada push a una rama `rc**`, sobre PHP 7.4, 8.0 y
8.5 en Linux y 8.5 en macOS.

## Diferencias con un system test

| Aspecto | Release test | System test |
|---|---|---|
| Qué ejecuta | el `.phar` vía `passthru()` / `shell_exec()` | el comando vía `$this->artisan()` |
| Dobles | ninguno | `FileUtilsFake`, `GitStagerFake`, fakes de hooks |
| Config | `self::TESTS_PATH . "/githooks.php"` + `--config` | igual, vía `buildInFileSystem()` |
| Aserciones | exit code, `getActualOutput()`, ficheros en disco | expectativas encadenadas de `PendingCommand` |
| Grupo | `@group release` (excluido por defecto) | ninguno |
| CI | `release.yml`, solo ramas `rc**` | `ci.yml`, cada push |

## Ubicación y nombres

`tests/System/Release/`, un fichero por feature: `<Feature>ReleaseTest.php`
(`ExecutionModesReleaseTest`, `OutputFormatsReleaseTest`). Si la feature tiene decision table,
el `factors-*.md` va en el mismo directorio (ver `factors-v2-removal.md`).
