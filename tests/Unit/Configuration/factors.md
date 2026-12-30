# Tabla de factores — `tests/Unit/Configuration/`

Componentes de parseo/validación de config con factores interactuando. Cada
entrada documenta la decision table que el `@dataProvider` correspondiente
materializa, para que quien toque el componente herede la tabla en lugar de
reinventarla.

## `HookConfiguration::fromArray()` — guard de referencia hook → target

**Fichero de test:** `HookConfigurationTest.php`
**Test:** `hook_target_reference_error_iff_target_in_neither_pool` (`@dataProvider hookTargetReferenceCases`)

**Código:** `src/Configuration/HookConfiguration.php:82-88`

```php
if (
    !in_array($target, $availableFlowNames, true)
    && !in_array($target, $availableJobNames, true)
) {
    $result->addError("Hook '$event' references '$target' which is not a defined flow or job.");
}
```

**Invariante:** para cada `HookRef`, se añade el error
`"Hook '<event>' references '<target>' which is not a defined flow or job."`
**si y solo si** `target ∉ availableFlowNames AND target ∉ availableJobNames`.

| Factor           | Clases de equivalencia |
|------------------|------------------------|
| `target ∈ flows` | presente / ausente     |
| `target ∈ jobs`  | presente / ausente     |

Decision table (2 factores → 4 filas, completa):

| target∈flows | target∈jobs | error? |
|--------------|-------------|--------|
| T            | T           | no     |
| T            | F           | no     |
| F            | T           | no     |
| F            | F           | **sí** ← clase patógena |

**Clase patógena (F,F):** es exactamente la que disparó el fallo de la pipeline
de release `26880755671` — un test redefinía sus flows con `setV3Flows(['shards'])`,
dejando el hook por defecto `pre-commit => qa` apuntando a un flow `qa` ya
inexistente. `flow shards` salía con código 1 antes de ejecutar nada.

**Mutantes que matan cada fila:**

- `LogicalAnd→Or` (`&& → ||`): lo distinguen **(T,F)** y **(F,T)** — con `||`
  esos casos producirían un error falso. Filas con `assertFalse(hasErrors())`.
- `FunctionCallRemoval` del 1er `in_array(flows)`: lo mata **(T,F)**.
- `FunctionCallRemoval` del 2º `in_array(jobs)`: lo mata **(F,T)**.
- `Concat` / `ConcatOperandRemoval` en el mensaje + interpolación `$event`/`$target`:
  los mata la fila **(F,F)** con `assertErrorEquals` (mensaje completo exacto).

(T,T) no mata `&&→||` por sí sola (ambos dan `false`), pero completa la tabla y
fija el contrato "presente en ambos pools ⇒ válido" contra regresiones futuras.

## `ConfigurationParser::findConfigurationFile()` — qué fichero se lee (4.1, directorio `.alfil/`)

```
INVARIANTE(S):
  I1. Sin `.alfil/alfil.php`, la búsqueda elige y avisa exactamente como en 4.0.
  I2. Un fichero que deja de leerse porque apareció `.alfil/alfil.php` se nombra en un aviso:
      los otros candidatos y cualquier `.local.php` que se quedó en la raíz o en `qa/`.
  I3. `--config` es la elección del usuario: ni precedencia ni avisos de búsqueda.
CLASE PATÓGENA: el override local que no se movió con el fichero principal. Se empareja por
  vecindad, así que deja de aplicarse sin que nada falle.
```

Orden de búsqueda: `.alfil/alfil.php` → `alfil.php` → `qa/alfil.php` → `githooks.php` → `qa/githooks.php`.
Solo cuentan ficheros regulares (`is_file`). En `.alfil/` solo se busca el nombre nuevo.

| `.alfil/alfil.php` | `alfil.php` | `qa/alfil.php` | `githooks.php` (raíz o `qa/`) | Elegido | Avisos | fila |
|---|---|---|---|---|---|---|
| sí | no | no | no | `.alfil/alfil.php` | — | 20 |
| sí | sí | * | * | `.alfil/alfil.php` | uno por cada ignorado, en orden de búsqueda | 21, 24 |
| sí | no | sí | * | `.alfil/alfil.php` | ídem | 22 |
| sí | no | no | sí | `.alfil/alfil.php` | ídem; sin deprecación | 23 |
| no | sí | sí | no | `alfil.php` | — (sin cambio) | 1, 31 |
| no | * | * | sí | el nombre nuevo si lo hay | legacy ignorado / deprecación (sin cambio) | 3–6 |
| no | no | no | no | — | «not found», nombra `.alfil/` | — |
| `--config=X` | * | * | * | `X` | ninguno | 12, 33, 34 |

| Override local | Resultado | fila |
|---|---|---|
| `.alfil/alfil.local.php` junto a `.alfil/alfil.php` | se fusiona | 25 |
| `alfil.local.php` o `githooks.local.php` en la raíz o en `qa/`, con `.alfil/alfil.php` elegido | aviso `… Move it to '.alfil/alfil.local.php'.` | 26, 27 |
| uno en `.alfil/` y otro fuera | el de `.alfil/` se fusiona, el otro se avisa | 28 |
| `.alfil/alfil.local.php` con el fichero principal en la raíz | no se empareja, sin aviso | 32 |

Adversarias: `.alfil` es un fichero regular (29); `.alfil/alfil.php` es un directorio (30); `.alfil/` vacío (31);
`.alfil/githooks.php` no es candidato (`it_does_not_look_up_the_legacy_name_inside_the_alfil_directory`).

Tests: `ConfigurationParserTest::it_resolves_the_configuration_file_name` (filas numeradas),
`CheckConfigurationFileJsonTest::it_reads_the_configuration_of_the_alfil_directory_first`.

## `ConfigurationParser::resolveJobInheritance()` — qué recibe un job con `extends`

```
INVARIANTE(S):
  I1. El hijo es el job que sería con todas sus claves escritas, y el padre sigue siendo el suyo.
  I2. Cada clave se hereda o se pisa entera: aquí nada se mezcla por dentro, al revés que en el
      `.local.php` (`tests/Integration/Configuration/factors-local-override.md`).
```

| El hijo dice | Recibe | test |
|---|---|---|
| nada, con el padre declarado antes o después | lo del padre | `it_resolves_a_three_level_inheritance_chain`, `jobsThatExtend` |
| un valor | el suyo | `child_keys_override_parent_keys_when_extending` |
| una lista más corta | la suya, entera | `jobsThatExtend` |
| la mitad de un mapa | la suya, entera | `jobsThatExtend` |
| `null` | `null`: deja de heredar | `jobsThatExtend`, `a_job_keeps_changes_or_drops_the_timeout_it_extends` |
| otro `type` con las mismas claves | las claves, sin avisos | `jobsThatExtend` |
| otro `type` al que le sobra una clave | las claves, y un aviso por la que sobra | `jobsThatExtend` |

| El padre es | Resultado | test |
|---|---|---|
| un job incompleto (sin `type`, `custom` sin comando) | error del padre, aunque el hijo esté completo | `parentsThatAreNotAJob` |
| él mismo, un ciclo, uno que no existe, algo que no es una cadena | error | `it_reports_error_when_…`, `it_detects_a_…_circular_extends` |

## `JobConfiguration::fromArray()` — las claves comunes, según el tipo

Hay tres listas de claves conocidas. La que falte en una es un aviso, y solo en los tipos de esa lista.

| Tipo | Lista | Las 14 claves comunes |
|---|---|---|
| con argumentos propios | `validateArguments()`, más su `ARGUMENT_MAP` | conocidas |
| `custom`, `script` | `validateMapLessJobKeys()` | conocidas |
| `commit-msg` | `validateCommitMsgKeys()` | error, salvo `warn-after` y `fail-after` |

`paths` no va en las filas de `phpunit`, `paratest` y `script`: su comando no las usa.

Tests, con una fila por cada tipo de `JobRegistry`: `every_type_takes_the_keys_common_to_all` y, para lo que esas
claves ponen en el comando, `JobBuildCommandTest::every_type_puts_the_common_keys_in_its_command`. Lo de `commit-msg`,
en `JobConfigurationCommitMsgTest`.

## `JobConfiguration::fromArray()` — el valor de `executable-prefix` de un job

```
INVARIANTE: un job que declara `executable-prefix` corre con ese prefijo, corre sin ninguno porque
            lo ha pedido (`''` o `null`), o la configuración es inválida. Nunca sin prefijo y sin decirlo.
```

| Factor | Clases | Frontera |
|---|---|---|
| A. Valor | cadena · `''` · `null` · lista · entero · `0` · `false` · `true` · float | `false` y `0`, que parecen un opt-out |
| B. Lista de claves del tipo | con argumentos propios (`phpstan`) · `custom` · `script` · `commit-msg` | `commit-msg`, que ya rechaza la clave |

| A \ B | `phpstan`, `custom`, `script` | `commit-msg` |
|---|---|---|
| cadena, `''`, `null` | válido | `not applicable` |
| cualquier otro | error: `'executable-prefix' must be a string or null.` | solo `not applicable`, sin un segundo error |

Clase patógena: un valor que no es una cadena con un prefijo global declarado. `FlowPreparer` lo leía como
«ninguno»: el job corría fuera del contenedor, el resto dentro, y `conf:check` daba el fichero por válido.

Tests: `the_executable_prefix_of_a_job_is_a_string_or_null` (las 27 celdas de la primera columna) y
`a_commit_msg_job_reports_its_executable_prefix_once_whatever_the_value`. Que `conf:check` no se rompa al leer
ese valor, en `RepeatedExecutablePrefixTest` (#16); con el binario, en `ExecutablePrefixReleaseTest`.

## `OptionsConfiguration::fromArray()` — el valor de `allocator`

```
INVARIANTE: sea cual sea el valor, la lectura acaba. El allocator es una estrategia conocida (la declarada,
            o `fifo`) y, si el valor no lo era, hay un único error que nombra las válidas y dice qué se
            recibió. Nunca una excepción.
```

| Factor | Clases | Frontera |
|---|---|---|
| Valor | ausente · estrategia (`fifo`, `greedy`) · cadena que no lo es · escalar que no es cadena (entero, float, `true`, `false`) · `null` · lo que no se puede escribir como texto (lista, mapa, lista vacía, objeto) | `'FIFO'` y `''`, a un paso de una estrategia; la lista `['fifo']`, que contiene una |

| Valor | Allocator | Error |
|---|---|---|
| ausente | `fifo` | ninguno |
| estrategia | la declarada | ninguno |
| otra cadena | `fifo` | `(got '<valor>')` |
| entero, float, `true`, `false`, `null` | `fifo` | el valor como texto, entre comillas: `'123'`, `'1.5'`, `'1'`, `''`, `''` |
| lista, mapa, objeto | `fifo` | el tipo, sin comillas: `(got array)`, `(got object)` |

Clase patógena: una lista o un objeto. El mensaje los convertía a texto para enseñarlos; PHP avisaba con
«Array to string conversion» y ese aviso era todo lo que decía `conf:check`, sin el resto de la validación.
En `flow` salía como una excepción que nombraba el fichero y la línea de Alfil.

Tests: `the_allocator_is_a_known_strategy_or_an_error_that_says_what_it_got` (la tabla entera, salvo «ausente»,
que es cualquier test que no declara la clave); con el binario,
`ConfCheckJsonReleaseTest::an_allocator_that_is_a_list_is_one_more_error`.
