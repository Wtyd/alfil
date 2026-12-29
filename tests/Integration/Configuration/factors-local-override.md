# Factores — `alfil.local.php` sobre el fichero compartido

Componente: `ConfigurationParser::mergeLocalOverride()`, que mezcla con `array_replace_recursive`
antes de resolver `extends` y de validar. Test: `LocalOverrideMergeTest`. Los atributos de las entradas
de un flow (`on`, `needs`, `only-files`) tienen los suyos en esta carpeta, y qué local se empareja con
qué fichero está en `tests/Unit/Configuration/factors.md`.

```
INVARIANTE(S):
  I1. Se lee lo mismo que si alguien hubiera escrito el local dentro del compartido: ni una clave más.
  I2. Se mezcla lo escrito, no lo resuelto: primero el local, después la herencia y la validación.
```

## Qué hay a cada lado

| Compartido | Local | Queda |
|---|---|---|
| un valor | un valor falso: `false`, `''`, `0` | el del local |
| un valor, o nada | `null` | `null`, que en cada clave dice lo que diría en el compartido |
| un mapa | un mapa con otra clave | las dos |
| un mapa | un número | el número |
| un número | un mapa | el mapa |
| una lista | una lista más corta, o con un índice | por posición: lo que no alcanza se queda |
| una lista | `[]` | la lista: no se vacía |
| nada | un evento, un flow o un job | se añade |

## Con herencia

| El local cambia | Queda |
|---|---|
| una clave del padre | cambia en los hijos que no la pisan, y solo en ellos |
| una lista del padre | los hijos heredan la lista ya mezclada |
| una lista que un hijo heredaba sin escribirla | en ese hijo se sustituye entera: no hay con qué mezclarla |
| `extends` en un job que no heredaba | hereda |
| el padre de un hijo | hereda del nuevo y de nada del viejo |

## Lo que solo está mal al juntarse

| El local pone | Error |
|---|---|
| una lista de jobs más corta con uno que ya estaba más allá | `declared more than once` |
| un límite por debajo del que ya había | `must be less than` |
| un flow con el nombre de un job | `declared as both job and flow` |
| `null` en un job o en un evento | el de quien espera un array |
