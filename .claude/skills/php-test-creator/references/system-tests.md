# System Tests — Guía de patrones

## Cuándo crear un system test

Cuando hay que verificar un **comando artisan de punta a punta**: signature, lectura de la
config en disco, runner, salida y exit code. Es el nivel obligatorio para un comando nuevo o
un flag nuevo en `app/Commands/`.

El comando corre dentro del container de Laravel Zero (`$this->artisan(...)`), no desde el
`.phar`. Lo que el comando lanza **sí son procesos reales**: no hay fake de ejecución.

## Base class

```php
use Tests\Utils\TestCase\SystemTestCase;

class MyCommandTest extends SystemTestCase
```

`SystemTestCase` extiende `ConsoleTestCase` y deja preparado:

- La carpeta del proceso, creada y destruida en cada test (`FileSystemTrait`). `self::TESTS_PATH`
  es esa carpeta: `testsDir/<grupo>[-<TEST_TOKEN>]` (`testsDir/main`, `testsDir/git`,
  `testsDir/main-3` con ParaTest o Infection). La nombra `tests/bootstrap.php`; así dos procesos
  de PHPUnit en el mismo checkout no se borran los ficheros. **Nunca escribir `'testsDir'` a
  mano**: siempre la constante.
- Si el test falla, su carpeta no se borra: pasa a `testsDir/failed/<Clase>-<test>@<carpeta>`.
- Una carpeta, un proceso: el primero que la toca la toma (`testsDir/.<carpeta>.lock`) y un
  segundo phpunit del mismo grupo se para con un mensaje. Para lanzar dos a la vez, dar al
  segundo `TEST_TOKEN=2`. Un test que trabaja en un sandbox de `/tmp` (`GitSandboxTrait`) y no usa
  la carpeta hereda de `ConsoleTestCase`, no de `SystemTestCase`.
- `$this->configurationFileBuilder`, con raíz en esa carpeta.
- `FileUtilsInterface` → `FileUtilsFake` (binding transitorio): los modos fast ven un set de
  cambios vacío y determinista, nunca el índice git real.
- `GitStagerInterface` → `GitStagerFake` y `ProgressOutputHandler` silenciado (de `ConsoleTestCase`).
- `ConfigurationParser` y el disco de `Storage` con raíz en esa carpeta, `HookInstaller`, `HookStatusInspector` y
  `ToolDetector` como fakes y `Printer` sin color. Estos se registran en
  `CreatesApplication::createApplication()` **durante el bootstrap**, con un gancho tras el registro
  de los providers: los comandos ya están construidos cuando corre `setUp()`, así que re-bindearlos
  ahí no tiene efecto. Un fake nuevo del que dependa un comando se añade en
  `replaceWhatTheCommandsDependOn()`, nunca en `app/` (`ShippedCodeTest` lo impide: el `.phar` no
  lleva `tests/`).

## Patrón de test

```php
<?php

declare(strict_types=1);

namespace Tests\System\Commands;

use Tests\Utils\TestCase\SystemTestCase;

class MyCommandTest extends SystemTestCase
{
    private string $configPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configPath = getcwd() . '/' . self::TESTS_PATH . '/githooks.php';
        $this->configurationFileBuilder->enableV3Mode()->buildInFileSystem();
    }

    /** @test */
    public function it_applies_fail_fast_via_cli_option()
    {
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Flows(['qa' => ['jobs' => ['ok_first', 'fail_mid', 'should_skip']]])
            ->setV3Jobs([
                'ok_first'    => ['type' => 'custom', 'script' => 'true'],
                'fail_mid'    => ['type' => 'custom', 'script' => '/bin/false'],
                'should_skip' => ['type' => 'custom', 'script' => 'true'],
            ])
            ->buildInFileSystem();

        $this->artisan("flow qa --fail-fast --config=$this->configPath")
            ->assertExitCode(1)
            ->containsStringInOutput('skipped by fail-fast');
    }
}
```

## Jobs: procesos reales, scripts triviales

El flow se ejecuta de verdad, así que los jobs del fixture son `custom` con un script mínimo:
`true` para el que pasa, `/bin/false` o `exit 1` para el que falla, `echo marker` cuando hay que
buscar su salida. No hace falta ninguna QA tool instalada.

**La config del test tiene que ser la del test.** Si un comando de ejecución acabara resolviendo
`qa/alfil.php` del propio repo, lanzaría la suite del proyecto como subproceso, que volvería a
lanzarla. Para evitarlo:

- pasar siempre `--config=$this->configPath` en `flow`, `flows` y `job`;
- tras tocar `FlowCommand`, `FlowsCommand`, `JobCommand` o el parseo de argumentos, ejecutar
  primero **un** test con `--filter` y `timeout` antes de lanzar el fichero entero:

```bash
timeout 30 php7.4 vendor/bin/phpunit --filter='it_applies_fail_fast_via_cli_option' tests/System/Commands/FlowCommandTest.php
```

## Fixtures

### ConfigurationFileBuilder

La config de un test sale **siempre** del builder. Si no sabe expresar algo, se le añade el método
que falte; no se escribe el fichero a mano ni con `var_export`.

Genera config hooks/flows/jobs. Recién construido (o tras `enableV3Mode()`) produce un flow `qa`
con dos jobs `custom` que pasan (`phpcs_src`, `phpstan_src`) enganchado a `pre-commit`.

```php
$this->configurationFileBuilder
    ->enableV3Mode()                                   // vuelve a los defaults
    ->setV3Hooks(['pre-push' => ['qa']])               // evento → targets
    ->setV3GlobalOptions(['processes' => 2])           // flows.options
    ->setV3Flows(['qa' => ['jobs' => ['a', 'b']]])     // reemplaza todos los flows
    ->addV3Flow('lint', ['a'], ['fail-fast' => true])  // añade uno, con options propias
    ->setV3Jobs(['a' => ['type' => 'custom', 'script' => 'true']])
    ->addV3Job('b', 'custom', ['script' => 'true'])
    ->buildInFileSystem();                             // escribe githooks.php en self::TESTS_PATH
```

| Método | Devuelve |
|---|---|
| `buildV3Array()` | la config como array |
| `buildV3Php()` / `buildPhp()` | el cuerpo de un `<?php return [...];` |
| `buildInFileSystem($path = '')` | nada; escribe el fichero bajo la raíz (o un subdirectorio) |
| `setName('alfil.php')` | cambia el nombre del fichero (por defecto `githooks.php`) |

El nombre por defecto es `githooks.php`, que el parser acepta como fallback deprecado. Usar
`setName('alfil.php')` cuando el test trate del lookup por nombre o del aviso de deprecación.

Cuando los defaults estorban, o el fichero no es una config v3 normal:

| Método | Para |
|---|---|
| `withoutDefaults()` | empezar de cero: el fichero lleva solo lo que diga el test (también un `alfil.local.php`) |
| `setV3Config($config)` | una config entera que llega como fila de un `@dataProvider` |
| `addRootKey('Options', [...])` | claves raíz que no son de v3 (v2, desconocidas) |
| `setBody('return true;')` | un fichero que no es una config |

```php
$this->configurationFileBuilder
    ->withoutDefaults()
    ->addRootKey('Options', ['execution' => 'full'])
    ->addRootKey('Tools', ['phpstan'])
    ->buildInFileSystem();
```

Fuera de los tests con builder propio (`Unit`, un sandbox): `new ConfigurationFileBuilder($directorio)`,
o `file_put_contents('alfil.php', $this->configurationFileBuilder->buildV3Php())`.

### Capturas de herramientas

La salida de phpstan, phpcs, paratest, etc. **no** se genera: se captura de la herramienta real y va
en `tests/fixtures/tool-outputs/` (su README dice cómo). Inventada, el test solo comprobaría que
Alfil entiende lo que creemos que la herramienta escribe. Es la única clase de datos que no sale
de un builder, junto con los ejemplos de `docs/`, que se leen de la página (`DocExampleTrait`).

### PhpFileBuilder

Genera ficheros PHP limpios o con errores que una tool concreta detecta. Solo hace falta cuando
el job del fixture es una tool real (poco habitual a este nivel; ver release tests).

```php
$builder = new PhpFileBuilder('File');
file_put_contents($this->path . '/src/File.php', $builder->build());
file_put_contents(
    $this->path . '/src/FileWithErrors.php',
    $builder->setFileName('FileWithErrors')->buildWithErrors([PhpFileBuilder::PHPCS, PhpFileBuilder::PHPMD])
);
```

Errores disponibles (constantes de `PhpFileBuilder`): `PHPMD`, `PHPCS`, `PHPCBF`,
`PHPCS_NO_FIXABLE`, `PHPSTAN`, `PARALLEL_LINT`, `PHPCPD`, `PSALM`.

### Controlar el set de cambios (modos fast)

Los comandos resuelven su runner en `handle()`, así que basta con dejar en el container un fake
ya configurado antes de llamar a `artisan()`:

```php
$fileUtils = new FileUtilsFake();
$fileUtils->setModifiedfiles(['tests/FooTest.php']);
$this->app->instance(FileUtilsInterface::class, $fileUtils);

$this->artisan("flow qa --fast --config=$this->configPath")
    ->assertExitCode(0)
    ->containsStringInOutput('no staged files match its paths');
```

| Setter de `FileUtilsFake` | Modo que alimenta |
|---|---|
| `setModifiedfiles()` | `--fast` (staged) |
| `setBranchDiffFiles()`, `setCurrentBranch()`, `setDetectedMainBranch()` | `--fast-branch` |
| `setWorktreeDiffFiles()` | `--fast-dirty` |
| `setDirectoryExpansion($dir, $files)`, `setFilesThatShouldBeFoundInDirectories()` | expansión de `paths` |

Un test que necesite el `FileUtils` real lo re-bindea en su propio `setUp()`
(ver `FlowCommand/JsonInputFilesContractTest`).

## Aserciones sobre la salida

`$this->artisan()` devuelve un `PendingCommand` con expectativas encadenables:

```php
$this->artisan("conf:check --config=$this->configPath")
    ->assertExitCode(0)
    ->containsStringInOutput('substring')
    ->notContainsStringInOutput('substring')
    ->matchesRegularExpression('/regex/')
    ->notMatchesRegularExpression('/regex/')
    ->expectsOutput('línea exacta')
    ->doesntExpectOutput('línea exacta')
    ->expectsTable($headers, $rows);
```

**Encadenar siempre sobre la llamada.** El `PendingCommand` se ejecuta y verifica al terminar su
sentencia. Una expectativa asignada después (`$this->containsStringInOutput = [...]` tras
`assertExitCode()`) nunca se comprueba: es un verde falso. `ConsoleTestCase::tearDown()` falla el
test si encuentra expectativas sin verificar.

### Salida JSON

Para aseverar sobre el payload, capturar stdout y decodificar. `PendingCommand` re-emite lo que
captura, así que un buffer exterior lo recoge:

```php
private function runJsonCommand(string $command): array
{
    ob_start();
    $this->lastExit = $this->artisan($command)->run();
    $output = trim((string) ob_get_clean());

    $decoded = json_decode($output, true);
    $this->assertIsArray($decoded, "Expected a JSON object on stdout, got:\n$output");

    return $decoded;
}
```

Comparar el payload completo o bloques enteros con `assertSame`, no campos sueltos.

## Qué cubrir en un comando

- Cada opción del signature, con un test que demuestre su **efecto** (no que "no crashea").
- Config inexistente → mensaje claro y exit 1, sin stack trace.
- Config v2 (`Options`/`Tools`) → mensaje "not supported since 4.0" y exit 1.
- Config con errores de validación → errores descriptivos.
- `--format` inválido → comportamiento definido (aviso por stderr y caída a `text`).

Si el flag cruza varios factores (modos de ejecución, mutua exclusión, cascada de options),
la decision table va en un `factors-*.md` junto al test (ver `factors-hook-install.md`).

## Ubicación

`tests/System/Commands/`, un fichero por comando: `FlowCommandTest.php`,
`CreateHookCommandTest.php`. Cuando un comando acumula un eje con muchos casos, ese eje va a un
subdirectorio con el nombre del comando: `FlowCommand/FilesFlagTest.php`,
`JobCommand/FastDirtyTest.php`.

`tests/System/CiFeatures/` (`@group ci-features`, base `CiFeatureTestCase`) es otra cosa: lanza
`php alfil` como subproceso para medir tiempos, RSS y git reales en los runners de CI.
