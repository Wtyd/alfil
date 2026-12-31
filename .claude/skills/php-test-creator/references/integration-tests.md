# Integration Tests — Guía de patrones

## Cuándo crear un integration test

Cuando el comportamiento a verificar solo aparece al **componer piezas reales**: varias clases
de `src/` cableadas entre sí, o una clase contra `git` de verdad. Sin comando artisan de por
medio (eso es un system test) y sin el `.phar` (eso es un release test).

En `tests/Integration/` conviven dos familias. Elige por lo que necesita el test, no por el
directorio.

| Familia | Base class | Grupo | Ejemplos |
|---|---|---|---|
| Composición en memoria | `PHPUnit\Framework\TestCase` | ninguno (corre en la suite por defecto) | `Execution/FlowAdmissionPropagationTest`, `Configuration/FlowOnLocalOverrideTest` |
| Git real en sandbox | `ConsoleTestCase` + `GitSandboxTrait` | `@group git` | `FileUtilsTest`, `GitStagerTest`, `RestageAfterFixTest` |

## Familia 1 — Composición en memoria

Colaboradores reales instanciados a mano. Sin container, sin fakes: el valor del test es que
nada está doblado.

```php
<?php

declare(strict_types=1);

namespace Tests\Integration\Execution;

use PHPUnit\Framework\TestCase;
use Wtyd\Alfil\Configuration\JobConfiguration;
use Wtyd\Alfil\Execution\FlowExecutor;
use Wtyd\Alfil\Jobs\CustomJob;
use Wtyd\Alfil\Output\NullOutputHandler;

class MyCompositionTest extends TestCase
{
    /**
     * @test
     * @dataProvider provideCases
     */
    public function skip_propagates_to_the_dependent_job(int $processes, string $reason): void
    {
        $executor = new FlowExecutor(new NullOutputHandler());
        $jobs = [new CustomJob(new JobConfiguration('B', 'custom', ['script' => 'echo never']))];

        // Helper privado del test: monta un FlowPlan con el mismo shape que FlowPreparer.
        $plan = $this->plan($jobs, $graph, $skippedJobs, $processes);
        $result = $executor->execute($plan, false);

        $results = $this->indexResults($result->getJobResults()); // nombre → JobResult
        $this->assertSame('needs A was skipped', $results['B']->getSkipReason());
    }
}
```

Ejemplo completo, con los helpers `plan()`, `graphFor()` e `indexResults()`:
`tests/Integration/Execution/FlowAdmissionPropagationTest.php`.

Puntos fijos de esta familia:

- **`NullOutputHandler`** como salida del executor: el test asevera sobre `FlowResult`, no sobre texto.
- **Jobs `custom` con `script`** (`true`, `echo x`, `exit 1`) en lugar de tools reales: procesos
  de verdad, baratos y deterministas.
- **Ejecutar en secuencial y en paralelo** (`processes` 1 y >1 en el provider): `FlowExecutor`
  tiene un camino distinto para cada uno y un bug puede vivir solo en uno de los dos.
- **Config en disco temporal** para lo que pasa por `ConfigurationParser`: directorio en
  `sys_get_temp_dir()`, un `githooks.php` (o `alfil.php`) y, si aplica, su `.local.php`
  emparejado; limpieza en `tearDown()`. El parser se instancia con
  `new ConfigurationParser($dir)`.

## Familia 2 — Git real en sandbox

Para clases que lanzan `git` contra el directorio de trabajo (`FileUtils`, `GitStager`) y para
el re-stage tras un fix.

```php
<?php

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Utils\TestCase\ConsoleTestCase;
use Tests\Utils\Traits\GitSandboxTrait;
use Wtyd\Alfil\Utils\GitStager;

/**
 * @group git
 */
class MyGitTest extends ConsoleTestCase
{
    use GitSandboxTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGitSandbox();   // repo nuevo en /tmp + chdir + commit inicial vacío
    }

    protected function tearDown(): void
    {
        $this->tearDownGitSandbox(); // vuelve al CWD original y borra el sandbox
        parent::tearDown();
    }

    /** @test */
    public function it_restages_only_what_changed_after_the_snapshot(): void
    {
        file_put_contents('Fixable.php', "<?php\n// before\n");
        shell_exec('git add Fixable.php');

        $stager = new GitStager();
        $snapshot = $stager->snapshotStagedFiles();          // lo que hace el executor antes de los jobs

        file_put_contents('Fixable.php', "<?php\n// after\n"); // lo que haría un job que aplica fixes
        $stager->stageModifiedSince($snapshot);

        $this->assertStringContainsString('// after', (string) shell_exec('git show :Fixable.php'));
    }
}
```

Reglas:

- **`ConsoleTestCase`, no `SystemTestCase`.** El test trabaja en el sandbox: no necesita la carpeta
  del proceso bajo `testsDir/`, y con `SystemTestCase` la crearía y la tomaría para nada.
- **Nunca operar sobre el repo del proyecto.** `GitSandboxTrait` crea el repo en
  `sys_get_temp_dir()` y hace `chdir()`; `$this->sandboxDir` es su ruta absoluta. Antes de este
  trait, un `git reset --hard` en `setUp` borraba el trabajo sin commitear del checkout.
- **Aserciones sobre el contenido exacto** (`git show :fichero`, `git diff --name-only`), no
  sobre "no falla": un fake que no reescribe nada pasaría en vacío.
- **Variables de entorno para procesos hijo**: Symfony Process construye el entorno con
  `getenv() ∩ $_SERVER`. Un `putenv()` solo no llega al job; hay que escribir también
  `$_SERVER['VAR']` y limpiar ambos en `tearDown()`.

## Grupos y cómo se ejecutan

`phpunit.xml` excluye por defecto `release`, `git`, `ci-features` e `integration`.

| Grupo | Qué marca | Cómo se lanza |
|---|---|---|
| (ninguno) | Familia 1 | suite por defecto |
| `git` | Familia 2 | `php7.4 alfil job phpunit-git --format=json` |
| `integration` | Tests de `tests/Unit/` que ejercitan el SUT real donde el unit usa dobles (`*IntegrationTest.php`: sampler de RSS, time budget) | `php7.4 alfil job phpunit-integration --format=json` |

En CI los tres corren juntos en el flow `ci-tests` (`phpunit`, `phpunit-git`, `phpunit-integration`).

`--group X` levanta la exclusión **solo de X**. Un test con dos grupos excluidos no corre con
ninguno de los dos por separado: usar `--group a,b` (con coma).

## Ubicación y nombres

`tests/Integration/`, nombrado por comportamiento, no por clase:
`FlowNeedsCompositionTest.php`, `RestageAfterFixTest.php`. Los subdirectorios `Configuration/` y
`Execution/` agrupan por la capa de `src/` que se compone.
