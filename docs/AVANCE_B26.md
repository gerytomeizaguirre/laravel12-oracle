# B-26 — Intervenciones vinculadas al período de indisponibilidad

Desarrollada sobre `6baf8eae8b60d645aadbd5370e4fa6806ba442a2` en el worktree `C:\Docker_php8\SIGO-b26-b31` (rama `feature/sigo-11-b26-b31`). Integrada en `feature/sigo-11-fase6-integracion` en la Ronda 0 de la Etapa A (2026-12-01), sin commit ni migración persistente: se aplicaron los 37 archivos auditados con hashes idénticos.

**Estado: IMPLEMENTADA Y PROBADA — CIERRE FUNCIONAL DE ETAPA A.** La certificación en Percona 8.4 queda pendiente para la Etapa C.

## Requisitos

Fuentes: `AUDITORIA_B19_B31_ETAPA_A.md` (fila B-26), `CIERRE_FUNCIONAL_SIGO_1_1.md` §3.2, `DECISIONES_D03_D08.md` §2.5 (A-08), `DECISIONES_D10_D11.md` y `AVANCE_B25.md` (contrato para B-26).

| Criterio | Fuente |
|---|---|
| Las intervenciones nuevas (M6.3) se vinculan al período correspondiente, sin otro tiempo manual que se sume | D-03 §2.5, «Nuevas intervenciones» |
| `indisponibilidad_minutos` existente se conserva como dato legado; no se convierte en períodos ni se le atribuyen fechas | D-03 §2.5, «Datos históricos» |
| Los cálculos nuevos usan solo períodos; nunca se suman ambas fuentes | D-03 §2.5; D-11 |
| Crear tickets u órdenes no abre períodos; el estado técnico no los abre ni los cierra | D-03 §2.5 |
| Disponibilidad porcentual, MTBF y OEE fuera del alcance | D-03 §2.5; D-11 |

Antes de B-26, `GuardarIntervencion` aceptaba minutos libres y la intervención no tenía relación con los períodos B-25. Esos minutos solo se mostraban (formulario, ficha de la orden, historial técnico, bitácora); ningún cálculo los usaba.

## Modelo funcional

- **Vínculo explícito:** la intervención tiene un `periodo_indisponibilidad_id` opcional, que también se copia en cada revisión inmutable. Un período puede tener varias intervenciones; cada intervención, como máximo un período. No hay vínculo automático por coincidencia de activo o fecha.
- **Validaciones en `GuardarIntervencion`:** se ejecutan dentro de la transacción, con la orden y el período bloqueados (`lockForUpdate`).
  - El período debe ser del mismo activo que la intervención. Un período de otro activo y un id inexistente reciben el mismo mensaje, sin revelar nada.
  - Debe coincidir en el tiempo con el trabajo: comenzar no después del fin real y no haber terminado antes del inicio real. Los bordes son inclusivos.
  - Sin activo intervenido, no se puede vincular un período.
- **Períodos abiertos:** se pueden vincular si comenzaron antes de que terminara el trabajo. Su cierre posterior sigue las reglas de B-25 y no cambia la intervención. Confirmado por el responsable del proyecto el 2026-12-01 (acuerdos funcionales 26 y 27).
- **Minutos nuevos:** `indisponibilidad_minutos` es `prohibited` en la solicitud y el formulario ya no tiene ese campo.
- **Minutos legados:**
  - una corrección los conserva sin cambios aunque no se envíen, y no admite sobrescribirlos;
  - una intervención con minutos legados no se vincula a un período, porque convertirlos requiere una regla institucional;
  - una guarda del modelo impide que una misma intervención tenga ambas fuentes.
- **Instantes:** B-26 no copia ni modifica los instantes, la causa ni la revisión de los períodos. La duración se calcula a partir del período (`PeriodoIndisponibilidad::duracionMinutos()`, null mientras sigue abierto).
- **Resumen del activo** (`ResumenIndisponibilidad`): en la página de indisponibilidad, dos cifras separadas que nunca se suman:
  - minutos de los períodos cerrados (los abiertos solo se cuentan);
  - minutos legados de las intervenciones anteriores, sin fechas atribuidas.

  No es un indicador de disponibilidad y no se conecta con M11.

## Código

| Archivo | Cambio |
|---|---|
| `database/migrations/2028_09_01_000001_vincular_intervenciones_periodo_b26.php` | Nueva: columna nullable con FK restrictiva en `intervenciones_mantenimiento` y `revisiones_intervencion` |
| `app/Actions/Mantenimiento/GuardarIntervencion.php` | Validación del período, conservación de minutos legados y auditoría del vínculo |
| `app/Http/Requests/Mantenimiento/GuardarIntervencionSolicitud.php` | Minutos `prohibited`; `periodo_indisponibilidad_id` entero opcional |
| `app/Models/IntervencionMantenimiento.php` | Campo versionado, relación `periodoIndisponibilidad()` y guarda contra las dos fuentes |
| `app/Models/PeriodoIndisponibilidad.php` | `intervenciones()` y `duracionMinutos()` |
| `app/Queries/Mantenimiento/OpcionesIntervencion.php` | Períodos de los activos posibles (50 más recientes y el vínculo vigente); minutos legados |
| `app/Queries/Activos/ResumenIndisponibilidad.php` | Nueva: resumen con las dos fuentes separadas |
| `app/Http/Controllers/Activos/IndisponibilidadController.php` | Intervenciones vinculadas por período y resumen |
| `app/Actions/Seguridad/RegistrarAuditoria.php` | `periodo_indisponibilidad_id` en las listas permitidas de `operacion` |
| `app/Queries/Operaciones/HistorialAuditoriaOperacion.php`, `app/Queries/Mantenimiento/HistorialTecnicoActivo.php` | Etiqueta del campo y carga anticipada del período |
| `resources/views/mantenimiento/intervenciones/formulario.blade.php` | Selector de período o minutos legados en solo lectura |
| `resources/views/operaciones/partials/intervencion.blade.php`, `resources/views/activos/partials/historial-tecnico.blade.php` | Período vinculado, dato legado o «Sin período vinculado» |
| `resources/views/activos/indisponibilidad.blade.php` | Resumen y columna «Intervenciones» con enlace autorizado a la orden |

## Permisos

- Vincular es parte de registrar o corregir la intervención (`participaEnIntervencion`): Operador activo, responsable de una actividad vigente de la orden y con el proceso al alcance. La orden debe estar en ejecución con la autorización técnica vigente.
- El Administrador, el Auditor, el Supervisor sin actividad, las asignaciones revocadas y las cuentas desactivadas no vinculan.
- Un operador de otro proceso que conoce el id de un período no puede vincularlo, porque el período debe ser del activo de su propia orden.
- Abrir, cerrar y corregir períodos siguen siendo actos de B-25: vincular no concede ninguno. Con el proceso inactivo, nadie abre períodos nuevos (probado). La intervención de una orden ya autorizada continúa con las reglas de M6.3, que no cambian, y solo puede vincular períodos existentes de su activo.
- El enlace de la página del activo a la orden vinculada solo aparece si la Policy permite ver esa orden. Si no, se muestra el código sin enlace.

## Integración con B-25

Se reutilizan `Activo::periodosIndisponibilidad()`, `PeriodoIndisponibilidad` y sus instantes reales; no se duplican fechas. La corrección de un período (causa o clasificación) no altera el vínculo. Las rutas, políticas y Actions de B-25 no cambian.

## Migración

`2028_09_01_000001_vincular_intervenciones_periodo_b26.php`:

- **Orden:** se ejecuta después de B-25 (`2028_08_01_000001`), de la que depende por la FK.
- **Carácter:** aditiva y nullable. No rellena ni modifica datos existentes.
- **Reversión:** se niega si existe algún vínculo, en intervenciones o revisiones.
  - En SQLite, quitar la columna reconstruye la tabla; se usa `PRAGMA defer_foreign_keys = ON` para que las FK hacia las intervenciones se comprueben al confirmar.
  - `PRAGMA foreign_keys` no actúa dentro de la transacción de la migración.
- **Pruebas:** solo en SQLite `:memory:`; no se ejecutó sobre datos persistentes.

Pruebas existentes actualizadas por la nueva regla:

- `HistorialMovimientosReservaE22Test` y `InteraccionesB27B25Test` añaden la migración a su inventario. `InteraccionesB27B25Test` revierte B-26 antes que B-25.
- `IntervencionesTest`, `CorrectivosTest`, `FechasUtcE23DTest`, `CicloTicketB19B20Test`, `CiclosResolucionB27Test`, `ResolucionM74Test` e `InteraccionesB27B25Test` enviaban minutos manuales como dato de relleno; ya no los envían.
- Las dos aserciones que comprobaban los minutos guardados (`45` y `90`) ahora comprueban `null`: el servidor ya no acepta minutos nuevos.
- `InteraccionesB27B25Test` simula el dato legado de 90 minutos con un registro anterior y comprueba que la intervención no queda vinculada automáticamente.
- La aserción de minutos negativos (`-5`) sigue fallando por la regla `prohibited`.

## Pruebas

`tests/Feature/Mantenimiento/IntervencionPeriodoB26Test.php` (9 pruebas):

1. Vínculo válido: revisión, bitácora con solo el identificador, instantes de los períodos sin cambios, fichas de la orden y del activo, y reenvío sin duplicar.
2. Período de otro activo, id inexistente (mismo mensaje), períodos sin coincidencia temporal antes y después, id no numérico y borde inclusivo.
3. Período abierto vinculado: su cierre y su corrección B-25 no alteran la intervención; el Operador no cierra; no hay cambio automático del estado técnico.
4. Minutos manuales nuevos rechazados (incluido 0). Los legados se conservan en una corrección, no se sobrescriben ni se vinculan, y la guarda del modelo impide ambas fuentes.
5. Corrección que retira el vínculo, con revisión, campos corregidos y bitácora antes/después.
6. Permisos: Administrador, Auditor, Supervisor y Operador sin actividad; revocación; cuenta desactivada; operador de otro proceso con un id ajeno.
7. Proceso inactivo: nadie abre períodos nuevos (Operador, Supervisor, Administrador). La orden ya autorizada continúa: el período del activo se vincula y el ajeno se rechaza, sin crear ni modificar períodos.
8. Integridad: FK restrictiva (el borrado fuera de Eloquent falla). La reversión se niega con vínculos y, sin ellos, se revierte y reaplica conservando intervenciones y minutos legados.
9. Resumen del activo: 130 min de períodos y 180 legados mostrados por separado (nunca 310); el período del otro activo no se cuenta.

## Acuerdos funcionales confirmados (2026-12-01)

El responsable del proyecto confirmó estas reglas (acuerdos 26–28 de `ACUERDOS_FUNCIONALES_SIGO_1_1.md`). Están acordadas funcionalmente, pero **no ratificadas formalmente** por el asesor.

- Los minutos manuales históricos se conservan como dato legado. En SIGO 1.1 no se convierten automáticamente en períodos ni se suman con las duraciones de los períodos. Coincide con D-03 §2.5, «Datos históricos».
- Las intervenciones nuevas usan el vínculo con un período, no minutos manuales.
- Se permite vincular una intervención a un período abierto.
- El período debe ser del mismo activo y superponerse en el tiempo con la intervención. No se exigen fechas ni duraciones iguales: la validación solo rechaza un período que empieza después del fin real o termina antes del inicio real.

La auditoría funcional (`C:\Docker_php8\SIGO-respaldos\auditoria-funcional-34-decisiones`) verificó que el código cumple estas reglas. No hubo reprogramación.

## Pendientes ajenos al cierre funcional de B-26

- **B-25** (no B-26):
  - correcciones de períodos con evidencia y aprobación independiente (acuerdo 28);
  - inicios retrospectivos con las causas y evidencias de D-03 §2.5, todavía institucionales.

  Mientras no existan, una avería anterior al registro de su período no puede vincularse.
- **Riesgo para B-25 (por probar):** cuando se habiliten las correcciones temporales, hará falta revalidar o advertir sobre los vínculos de B-26 cuyo período deje de superponerse con la intervención.
- **Otros vínculos de D-03 §2.5** (tickets u órdenes con períodos): fuera del alcance auditado de B-26.
- **Indicadores D-11** (disponibilidad porcentual, MTBF, OEE): diferidos fuera de SIGO 1.1.
- **Ratificación formal** de los acuerdos 26–28 por el asesor.

**Estado: IMPLEMENTADA Y PROBADA — CIERRE FUNCIONAL DE ETAPA A.** Lo que queda pendiente es solo la certificación de la Etapa C, la ratificación formal y trabajo de otras brechas.
## Certificaciones Percona 8.4

- `ALTER TABLE` con FK restrictiva sobre tablas con datos, y su reversión con datos representativos.
- Bloqueos `FOR UPDATE` de orden y período con correcciones simultáneas de la intervención y cierres del período.
- Comparación de identificadores y precisión de `dateTime(6)` frente a `timestamp` en los bordes del intervalo.
- Plan de la consulta de opciones (dos consultas, sin `LIMIT` en subconsultas `IN`) y del resumen por activo.
