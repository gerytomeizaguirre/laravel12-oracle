# B-25 — Períodos de indisponibilidad por activo

Base: `21ee99bab12cd7a8ff7b129707c33dbb6808afae`, rama `feature/sigo-11-b25`. Desarrollo local sin commit ni migración persistente.

## Definición y matriz previa

La auditoría `AUDITORIA_B19_B31_ETAPA_A.md` define B-25 como **períodos de indisponibilidad por activo**: inicio y fin reales, instantes de registro y control de solapamientos. D-03 §2.5/A-08 añade causa, clasificación programada/no programada, quién abre y cierra, correcciones auditadas, estado técnico independiente e historial. B-26 es posterior: vincular intervenciones al período, retirando el tiempo manual nuevo sin sumar dos veces el legado.

| Criterio | Antes | Implementado | Pendiente o límite |
|---|---|---|---|
| Fuente temporal | `estado_tecnico` actual y `indisponibilidad_minutos` manual | `periodos_indisponibilidad` por activo con inicio/fin reales y registrados, actor y clasificación | No se atribuyen fechas a minutos legados |
| Apertura y cierre | No existían | `GestionarIndisponibilidad` y rutas de ficha; sellos UTC del servidor | Inicios retrospectivos bloqueados hasta definir evidencia |
| Solapamiento | Sin intervalos | Bloqueo del activo, validación de período abierto e índice único nullable `abierto_activo_id`; intervalos consecutivos no se superponen | Dos conexiones simultáneas y deadlocks requieren Percona 8.4 |
| Roles y ámbito | Alcance de `Activo::visiblePara` | Supervisor a cargo del área y asignado al proceso abre/cierra; Operador asignado a orden vigente del activo abre; Auditor solo consulta; Administrador no actúa | Revocación revalidada en la Action |
| Correcciones | No existían | Revisión de causa/clasificación con motivo, valores anteriores, token y actor inmutables | Corrección de fechas requiere evidencia pendiente de ratificación |
| Estado técnico | Actual independiente | Advertencia ante estado operativo con período abierto o fuera de servicio sin período | Ningún cambio automático de estado |
| Vínculos | Tickets/órdenes independientes | Activo identificado; se prepara relación para consultas B-26 | Vincular intervención, ticket u orden se reserva a B-26 o decisión específica |

## Modelo, permisos y seguridad

La migración aditiva `2028_08_01_000001_crear_periodos_indisponibilidad_b25.php` crea los períodos y correcciones. El índice único de abierto impide dos períodos abiertos del mismo activo en SQLite y MySQL; el bloqueo `lockForUpdate` del activo serializa solicitudes en Percona. El servidor fija los tiempos de inicio y cierre; el cliente no los determina. Un reenvío con el mismo token no duplica el período, cierre ni auditoría. Un token con contenido distinto se rechaza. Las correcciones exigen revisión vigente y conservan causa, clasificación, motivo, actor y fecha anteriores; no cambian instantes históricos. La reversión se niega si hay períodos o correcciones.

`ActivoPolicy` reutiliza `FacultadesMedicion` y `Activo::visiblePara`. Se comprueba el permiso dentro de la transacción y en cada solicitud. Las rutas anidadas comprueban que el período pertenece al activo. Los motivos y tokens no se copian a `eventos_auditoria`. El historial se pagina y solo aparece para quien puede consultar el activo. El Administrador conserva la lectura de la ficha según su facultad previa, pero no abre, cierra ni corrige períodos.

La nueva migración obligó a actualizar dos pruebas de inventario y reversión existentes: `HistorialMovimientosReservaE22Test` incluye su nombre en el orden esperado, y `MigracionCiclosB19DownTest` calcula cuántas migraciones posteriores debe revertir antes de B-19. No se cambiaron las migraciones históricas ni sus guardas. Ambas pruebas dirigidas pasaron con 18 pruebas y 115 aserciones.

## Contrato para B-26

B-26 podrá consultar `Activo::periodosIndisponibilidad()` y `PeriodoIndisponibilidad` (`id`, `activo_id`, `inicio_real_at`, `fin_real_at`, `inicio_registrado_at`, `fin_registrado_at`, `programada`, `revision`). Deberá asociar una intervención a **un período del mismo activo**, verificar el intervalo y definir si puede usar uno abierto. No debe sumar `intervenciones_mantenimiento.indisponibilidad_minutos` a la duración del período. Las intervenciones anteriores mantienen sus minutos como legado y no se convierten en períodos. B-25 no modifica `GuardarIntervencion`, el dashboard, los informes ni sus cálculos.

## Límites y decisiones pendientes

- D-03 §2.5: catálogo de causas admitidas y evidencia para inicios retrospectivos. Hasta ratificar, la causa es texto descriptivo y solo se captura un inicio inmediato con hora de servidor. La corrección de fechas no está habilitada.
- La vinculación opcional con tickets, órdenes e intervenciones y la exclusión de minutos nuevos corresponden a B-26; no se deducen relaciones por coincidencia de activo o fecha.
- No se calculan disponibilidad porcentual, MTBF ni OEE: requieren captura completa y validada (D-11). Un período sin registros no se muestra como disponibilidad acreditada.
- La inmutabilidad de filas confirmadas se protege en Eloquent y la Action; restricciones y concurrencia bajo Percona 8.4 siguen pendientes de certificación. La unicidad SQL protege aperturas, pero la verificación de intervalos históricos y los reintentos simultáneos deben probarse con conexiones independientes.

**Estado: PARCIAL.** Se implementó la captura inmediata, la seguridad y el historial autónomos de B-25. No se declara completo mientras la evidencia retrospectiva, las correcciones temporales y la certificación de concurrencia sigan pendientes.

## Validación local

- Prueba dirigida B-25: 13 pruebas, 57 aserciones, sin fallos.
- Las dos pruebas de inventario y reversión afectadas por la nueva migración: 18 pruebas, 115 aserciones, sin fallos.
- Primera regresión de 188 archivos: detectó dos expectativas antiguas de inventario de migraciones; se corrigieron las pruebas, sin cambiar migraciones históricas.
- Regresión final: **1 898 pruebas y 29 841 aserciones**, 16 bloques secuenciales con 188 archivos ejecutados exactamente una vez, 0 fallos, 0 errores y 0 omisiones. Los informes JUnit quedan en `storage/framework/testing/b25-validacion/` (ignorado). No fue una ejecución monolítica.
- `php -l` de los PHP afectados, Pint en modo comprobación y `git diff --check`: correctos. La vista nueva se compiló en pruebas Feature y Vite se compiló con configuración temporal aislada que no lee `.env`.

No se ejecutaron migraciones persistentes ni pruebas Percona. La concurrencia entre conexiones independientes, los bloqueos `FOR UPDATE`, las restricciones y las reversiones con datos representativos requieren certificación en Percona 8.4.
