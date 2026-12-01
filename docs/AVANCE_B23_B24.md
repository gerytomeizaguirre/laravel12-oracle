# SIGO 1.1 — Avance B-23 y B-24

Base de trabajo: `903cf077ee24c7f9de81573d880aaea3561c4bc8`, rama `feature/sigo-11-b23-b24`. Implementación local, sin despliegue ni migraciones.

## Alcance y regla aplicable

La matriz vigente define **B-23** como «Administrador sin detalle económico» y **B-24** como «Bitácora con campos económicos ocultos al Administrador». B-23 exige proteger Policies, consultas, paneles, rutas, descargas y exportaciones. B-24 exige ocultar los campos económicos en la lectura administrativa de la bitácora, conservando el evento original.

El permiso `presupuestos.consultar` queda limitado a Supervisor y Auditor. El Administrador conserva la administración de catálogos y la consulta operativa de órdenes, pero no obtiene presupuesto, movimientos, importes, reportes económicos ni series económicas por su rol. El alcance del Auditor continúa limitado a sus procesos con asignación vigente (`proceso_usuario.activo`). El Supervisor responsable conserva la lectura del presupuesto de su orden según D9 de `DECISIONES_D04_D05_D07.md` §2.4.2, sin acceso automático a gastos ni pagos individuales. Para el detalle de movimientos, un Supervisor necesita una designación económica vigente, específica y compatible con el proceso; la excepción por acto no concede listados generales.

| Rol / condición | Presupuesto de orden | Movimientos y evidencias económicas | Informe y tendencia económicos | Administración de catálogos |
| --- | --- | --- | --- | --- |
| Administrador | No | No | No | Sí |
| Supervisor responsable sin designación | Resumen y partidas de su orden | No | No | No |
| Supervisor con designación vigente | Según facultad y ámbito | Según facultad y ámbito | Solo órdenes dentro del ámbito económico | No |
| Operador | No | No | No | No |
| Auditor asignado al proceso | Lectura | Lectura | Solo procesos asignados | No |
| Auditor sin asignación o revocado | No | No | No | No |

Las consultas económicas se limitan mediante `Operacion::finanzasVisiblesPara` antes de agregar o exportar. El panel, el centro de mando, el informe R6 y las tendencias económicas reutilizan ese alcance. Las rutas de gastos, pagos, conciliación, comprobantes y correcciones verifican `verDetalleEconomico` en servidor; la ruta presupuestaria usa `verPresupuesto`. La vista previa y los formatos PDF/XLSX comparten la misma consulta autorizada. No se modificaron fórmulas, importes, movimientos ni documentos históricos.

## Bitácora

`ProyeccionAuditoriaEconomica` crea una copia de lectura del evento para el Administrador cuando el evento pertenece a presupuesto, compromiso, gasto, pago, conciliación o cierre financiero, o representa una designación económica o solicitud presupuestaria. Sustituye acción y campos por una descripción genérica y omite `valores`; no modifica `eventos_auditoria`. Se aplica al historial visible de operaciones y usuarios. Los lectores económicos autorizados conservan la información original dentro de sus expedientes. La proyección no sustituye las Policies de acceso al expediente.

## Pruebas y límites

Las pruebas nuevas comprueban rutas directas, panel, informe, exportación, tendencia, lectura D9 tras revocar designación, alcance del Auditor tras revocar asignación y proyección de bitácora con conservación del original. Las pruebas anteriores de cifras económicas se ejecutan con un Supervisor designado o Auditor asignado, manteniendo sus aserciones de exactitud y de ausencia de doble conteo.

Validación local con PHP 8.4.28 y SQLite en memoria: regresión financiera dirigida, **525 pruebas y 11,380 aserciones**; suite completa, **1,818 pruebas y 28,793 aserciones**, sin errores ni fallos. Sintaxis PHP comprobada en 22 archivos; Pint y `git diff --check` correctos. Las vistas afectadas se renderizaron en pruebas Feature. No se cambiaron recursos frontend, así que no fue necesario un build de Vite. Percona 8.4 y la integración con otras ramas quedan pendientes.

La certificación de concurrencia y rendimiento en Percona 8.4 sigue pendiente. La integración con B-22/B-30 requiere revisar `OperacionPolicy` y `Rol` porque esas entregas también tratan privilegios administrativos; esta ronda no modifica sus Actions operativas. Las decisiones de D-23 sobre ajustes posteriores al cierre permanecen bloqueadas. No se crean categorías nuevas de confidencialidad.

**Límite identificado:** el valor nominal de los contratos y sus documentos firmados pertenecen al expediente contractual M8/B-09. La matriz define B-23 para M10/M11 y no establece si ese valor contractual debe ocultarse también al Administrador. `ContratoPolicy` sigue permitiendo su consulta contractual. Extender B-23 a ese expediente requiere una regla explícita y coordinación con B-09; esta entrega protege presupuesto, movimientos, paneles e informes económicos de M10/M11 sin alterar la formalización contractual.
