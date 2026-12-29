# Tabla de factores — qué jobs comparten la máquina

Un job arranca si lo que pide, sumado a lo que piden los que ya corren, cabe en el presupuesto del
flow. Son dos presupuestos con las mismas reglas: `processes` para los cores y `memory-budget.warn-above`
para la memoria reservada.

| Factor | Clases |
|---|---|
| Presupuesto | cores · memoria |
| Suma de los dos jobs | igual al presupuesto · uno más |
| Un job solo | cabe · pide más que el presupuesto entero |

| Lo que piden | Qué pasa |
|---|---|
| la suma es igual al presupuesto | corren a la vez |
| la suma se pasa en uno | corren de uno en uno |
| uno pide más que el presupuesto | se le recorta al presupuesto: corre solo, y corre |

**Clase patógena**: el job que pide más que el presupuesto. Sin el recorte no cabe nunca, ni con la
máquina vacía.

Antes que estas cuentas hay un número de huecos: cuántos jobs caben a la vez empezando por los más
baratos (`ThreadBudgetAllocator`, con sus unitarios). Con dos jobs que no caben juntos sale uno, y el
flow va de uno en uno sin mirar nada más. Por eso cada caso lleva un tercer job de un core.

Cuál de los que esperan entra primero (`allocator`) está en
`tests/System/Commands/factors-flow-options.md` §3; las cuentas de cada estrategia, en
`tests/Unit/Execution/Admission/`.
