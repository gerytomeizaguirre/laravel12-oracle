# Relación entre proyectos, orden central, autorización técnica y tareas nuevas

Rama `feature/sigo-11-fase6-integracion`, base `a083960`. Documento de diseño funcional; **no describe funcionalidad
implementada**.

## Estado del documento

| Categoría | Significado en este documento |
| --- | --- |
| **Implementado** | Comportamiento actual comprobado en el código (sección 1). |
| **Acordado funcionalmente** | Decisiones D1–D10 acordadas en la sesión de diseño (sección 15). No están implementadas y no constituyen una ratificación institucional formal. |
| **Pendiente de validación técnica** | Detalles de diseño que deben revisarse antes de programar (sección 15.2). |
| **Etapa futura** | Trabajo planificado en el plan de la sección 14; la etapa 5 requiere revisión técnica independiente. |

Este documento no modifica código, rutas, migraciones, seeders, pruebas ni datos.

Términos:

- **Orden central**: la `Operacion` M5 a la que apunta `proyectos.operacion_id` (única por proyecto).
- **Actividad M5**: `Actividad` (tabla `actividades`) de la orden.
- **Tarea M5**: `Tarea` (tabla `tareas`), subdivisión de una actividad M5.
- **Tarea nueva**: `TareaTrabajo` (tabla `tareas_trabajo`), del módulo de infraestructura y mantenimiento; pertenece a
  un `Mantenimiento` o a un `Proyecto`. **No es la misma entidad que la tarea M5 y no se fusionarán** (D1).

## 1. Arquitectura actual comprobada (implementado)

### 1.1 Proyecto y orden central

- `proyectos.operacion_id` es único y obligatorio (`2027_04_01_000001_crear_proyectos_m81.php`); `Proyecto::operacion()`.
- `CrearProyecto` (`app/Actions/Proyectos/CrearProyecto.php`) crea la orden en **Borrador** y después el proyecto; no
  planifica actividades ni solicita autorización.
- Nombre, objetivo y fechas viven en la orden. `proyectos.alcance`, `modalidad`, `coordinador_id` y
  `justificacion_mixta` viven en el proyecto y se versionan en `versiones_proyecto` (`ActualizarProyecto`).
- Cronograma M8.3: `hitos_proyecto` → `entregables_proyecto` (con `tipo_ejecucion` interna/externa y
  **`actividad_id` opcional hacia una actividad vigente de la orden central**, validado en
  `GestionCronograma::validarEntregable`) → `asignaciones_ejecutor` (usuario interno o proveedor + contrato).
- `ProyectoPolicy::gestiona` (B-30): solo el Supervisor del área con el proceso asignado; el Administrador solo con el
  ajuste temporal de revisión (`RevisionAsesor`).

### 1.2 Autorización técnica (M5.3)

`app/Queries/Operaciones/AutorizacionOrden.php`:

- `alcance()` toma de la orden: nombre, objetivo, descripción, área, supervisor, proceso, subárea, activo, fecha de
  inicio y fecha límite; y de cada **actividad no cancelada**: id, nombre, descripción, responsable, fechas y versión
  de catálogo. Las reservas se copian solo como información.
- `huella()` es SHA-256 de la orden y las actividades (sin códigos ni reservas). **Tareas M5, avance, estados,
  prioridad, notas, reservas, proyecto, hitos, entregables y `TareaTrabajo` no forman parte de la huella.**
- `estado()` compara la huella de la última solicitud con la actual: Pendiente/Aprobada pasan a **Desactualizada** si
  cambia; sin solicitudes y con la orden ya iniciada se considera **SinControl** (órdenes anteriores a M5.3).
- `impedimentoParaIniciar()` exige Aprobada (y presupuesto aprobado si existe); `impedimentoParaContinuar()` admite
  Aprobada o SinControl.
- `solicitudes_autorizacion` guarda `huella` y `alcance` (JSON), **sin versión del algoritmo de huella**.
- Solicitar: `OperacionPolicy::solicitarAutorizacion` (quien gestiona la orden, orden no terminal; M5.3 admite
  Planificada, En ejecución y En revisión). Decidir: `OperacionPolicy::decidirAutorizacion` (Supervisor aprobador
  designado del área, con el proceso, que no sea el supervisor de la orden ni responsable de una de sus actividades).

### 1.3 Consumidores actuales de la autorización

| Consumidor | Regla aplicada |
| --- | --- |
| `CambiarEstadoOperacion` | Iniciar exige Aprobada; continuar admite Aprobada/SinControl |
| `ActualizarAvanceActividad`, `CambiarEstadoActividad`, `GestionarTarea::completar` | `impedimentoParaContinuar` |
| `ActividadPolicy::agregarEvidencia` | Aprobada (evidencia tras corrección) |
| `CambiarEstadoReserva`, `SolicitarRecepcion`, `GuardarIntervencion` | Continuar / recepción |
| `PresentarEntregable` | **Aprobada estricta**: no acepta SinControl porque «toda orden de proyecto nace en borrador» |
| `GestionTareasTrabajo` / `TareaTrabajoPolicy` | **Ninguna** |

Pruebas: `tests/Feature/Ordenes/AutorizacionOrdenesTest.php`, incluida la regresión
`test_autorizacion_desactualizada_impide_completar_tareas_m5` (añadida localmente, todavía sin commit). Para tareas
nuevas, `tests/Feature/Infraestructura/CrudTareasFase2Test.php` y `MantenimientosTareasFase1Test.php`, que no tratan
la autorización.

### 1.4 Tareas nuevas (`TareaTrabajo`)

- Esquema (`2028_10_01_000001_crear_infraestructura_mantenimientos_presupuesto_anual.php`): `mantenimiento_id` **o**
  `proyecto_id` (exactamente uno, `TareaTrabajo::booted`), `descripcion`, `responsable_id`, `fecha_prevista`, `estado`
  (`pendiente`, `en_progreso`, `completada`), `comentario`, **una sola evidencia** (`evidencia_ruta`/`evidencia_nombre`),
  `completada_at`, borrado lógico con motivo. **Sin vínculo con actividad, entregable ni orden.**
- Rutas `tareas-trabajo.*` en `routes/infraestructura-mantenimiento.php` → `TareaTrabajoController` →
  `GestionTareasTrabajo`.
- `crearEnProyecto`: autoriza `gestionarEn` (→ `ProyectoPolicy::gestionarObra`: orden no cancelada + gestiona) y
  exige responsable activo con acceso al proceso.
- `avanzar`: `TareaTrabajoPolicy::avanzar` = responsable o gestor; en proyectos **no comprueba estado de la orden ni
  autorización**; admite cualquier estado destino, incluido `completada` → `pendiente` (borra `completada_at`), y una
  evidencia nueva **reemplaza** la referencia anterior.
- `reasignar` en proyectos acepta **cualquier usuario activo**, sin comprobar el proceso.
- `TareaTrabajo::scopeVisiblePara` incluye `orWhere('responsable_id', $actor->id)`: el responsable ve la tarea y, en la
  ficha, el código y nombre de la orden central aunque haya perdido el proceso.

## 2. Inconsistencia identificada

La autorización técnica controla la ejecución por la vía M5 (actividades, tareas M5, entregables, reservas, recepción),
pero las tareas nuevas de proyecto ejecutan trabajo sin consultarla:

1. **Ejecución sin autorización**: una tarea de proyecto pasa a «En progreso» y «Completada», con comentario y
   evidencia, con la orden en Borrador, Planificada sin aprobación o con autorización pendiente, devuelta, rechazada o
   desactualizada. Caso real en datos demo: `DemoInfraestructuraSeeder` crea «Construcción de subestación eléctrica
   (demo)» (orden en Borrador, sin actividades) con tres tareas asignadas al operador, que puede completarlas.
2. **Alcance no representado**: las tareas nuevas no están en la huella ni vinculadas a nada que lo esté.
3. **Estados terminales**: con la orden Cancelada o Finalizada, el responsable conserva `avanzar`.
4. **Historia mutable**: una tarea completada puede reabrirse y su evidencia anterior deja de estar referenciada
   (solo queda el evento en `eventos_mantenimiento`).
5. **Responsable fuera de alcance**: `reasignar` no comprueba el proceso y el responsable conserva visibilidad.
6. **Orden En revisión**: la planificación de tareas nuevas puede cambiar mientras la orden está en recepción.
7. **Independencia**: el responsable de una tarea nueva puede aprobar la orden que autoriza su propio trabajo.

Brecha adyacente: `proyectos.alcance`, `modalidad`, hitos y entregables **no** están en la huella (objetivo de D2,
etapa 5).

## 3. Reglas funcionales (acordadas funcionalmente, no implementadas)

| Regla | Contenido | Origen | Etapa |
| --- | --- | --- | --- |
| R1 | La orden central es la **única referencia de autorización técnica** del proyecto; no hay autorización paralela para tareas. | Diseño | 3 |
| R2 | Toda tarea nueva de proyecto debe estar **vinculada a una actividad vigente de su orden central** para ejecutarse. El vínculo es opcional mientras la tarea solo esté en planificación. | D1 | 2–3 |
| R3 | **Planificar no exige autorización vigente**: crear, editar, vincular, reasignar (dentro del proceso), eliminar no completadas y restaurar, si la policy lo admite y la orden está en Borrador, Planificada o En ejecución. | D1, D6 | 1–2, 4 |
| R4 | **Ejecutar exige** orden En ejecución, actividad vinculada vigente y En ejecución, y autorización **Aprobada** sobre el alcance vigente. Ejecutar = iniciar, registrar avance o comentario de ejecución, adjuntar evidencia, completar. | D1, D3 | 3 |
| R5 | **Trabajo nuevo = actividad nueva**: un trabajo no contemplado se incorpora como actividad M5 (o modificando una), lo que cambia la huella y bloquea la ejecución hasta reautorizar. Una tarea no amplía el alcance por sí misma. | D1 | 2–3 |
| R6 | La pérdida de vigencia de una autorización **no borra ni revierte** avances, comentarios, evidencias ni tareas completadas; solo bloquea nuevas escrituras de ejecución. | Diseño | 3 |
| R7 | Una tarea completada **no vuelve** a pendiente ni en progreso por la operación de avance. La corrección requerirá un procedimiento específico, autorizado, justificado y auditable, **no incluido en este plan**. | D4 | 1 |
| R8 | **Historial de evidencias por tarea**: una evidencia nueva nunca elimina la referencia a otra anterior; las evidencias de tareas completadas se conservan íntegras. | D5 | 1 (protección), 4 (historial) |
| R9 | **SinControl no exime**: las tareas de proyecto exigen autorización Aprobada (criterio de `PresentarEntregable`). Los proyectos históricos no se modifican automáticamente; los casos especiales se identifican y regularizan (sección 9). | D3 | 3 |
| R10 | **Orden En revisión**: sin cambios ordinarios de planificación de tareas del proyecto; la modificación pasa por la devolución/corrección autorizada de M5 (En revisión → En ejecución con motivo). La consulta se mantiene. | D6 | 4 |
| R11 | **Independencia**: el responsable de una tarea nueva del proyecto no aprueba la orden central; se conservan las restricciones M5 existentes. | D7 | 4 |
| R12 | **Acceso por proceso**: figurar como responsable no da acceso operativo sin el proceso; la participación histórica se conserva y la consultan Supervisores y Auditores autorizados. | D8 | 1 (reasignar), 4 (consulta y evidencias) |
| R13 | **Sin excepciones para erratas**: todo cambio en elementos de la huella invalida la autorización, aunque sea ortográfico. | D9 | — (comportamiento actual) |
| R14 | Policies y autorización técnica son **controles independientes y acumulativos**: la policy decide quién; la autorización decide si se puede ejecutar ahora. | Diseño | 1–4 |
| R15 | Las tareas nuevas de **mantenimientos** no cambian: no tienen orden central. | Diseño | — |
| R16 | Cantidades y unidades estructuradas para trabajos que dependan de cantidades, integradas al alcance controlado cuando sean técnicamente relevantes. **Sin cambio de esquema hasta la etapa 5.** | D10 | 5 |

## 4. Matriz de estados y operaciones (tareas de proyecto; comportamiento acordado)

Condiciones comunes a toda escritura: usuario activo, **con acceso al proceso** del proyecto (R12) y la policy vigente
(gestor = Supervisor del área con el proceso según `ProyectoPolicy::gestionarObra`; Administrador solo con el ajuste
de revisión; responsable = `responsable_id`). Operador y Auditor no gestionan; Auditor solo consulta. Usuario de otra
área o sin el proceso: **denegado** en todas las operaciones, incluida la consulta del estado de autorización.

Autorización: **OK** = Aprobada vigente. **BLQ** = SinSolicitar, Pendiente, Devuelta, Rechazada, Desactualizada y
SinControl (R9).

| Operación | Quién | Borrador / Planificada | En ejecución + OK | En ejecución + BLQ | En revisión | Finalizada / Cancelada | Etapa |
| --- | --- | --- | --- | --- | --- | --- | --- |
| 1. Crear tarea (con o sin actividad) | Gestor | Permitido | Permitido | Permitido | **Denegado** (R10) | Denegado | 2, 4 |
| 2. Editar descripción/fecha/actividad | Gestor; tarea no completada | Permitido | Permitido | Permitido | **Denegado** | Denegado | 2, 4 |
| 3. Asignar/reasignar responsable | Gestor; responsable activo **con el proceso** | Permitido | Permitido | Permitido | **Denegado** | Denegado | 1, 4 |
| 4. Iniciar | Responsable o gestor | Denegado | Permitido si la actividad está En ejecución | **Denegado** | Denegado | Denegado | 1, 3 |
| 5. Registrar avance/comentario | Responsable o gestor | Denegado | Permitido | **Denegado** | Denegado | Denegado | 1, 3 |
| 6. Adjuntar evidencia | Responsable o gestor; tarea no completada | Denegado | Permitido (se añade al historial) | **Denegado** | Denegado | Denegado | 1, 3, 4 |
| 7. Completar | Responsable o gestor | Denegado | Permitido | **Denegado** | Denegado | Denegado | 1, 3 |
| 7b. Reabrir completada | — | Denegado | Denegado (R7) | Denegado | Denegado | Denegado | 1 |
| 8. Eliminar (no completada) | Gestor, con motivo | Permitido | Permitido | Permitido | **Denegado** | Denegado | 4 |
| 8b. Restaurar | Gestor | Permitido | Permitido | Permitido | **Denegado** | Denegado | 4 |
| 9. Solicitar autorización | Gestor de la orden | Planificada con planificación completa (M5.3) | No aplica | Permitido | Permitido (M5.3) | Denegado | Implementado |
| 10. Aprobar | Aprobador designado e independiente (R11) | Según M5.3 | — | Según M5.3 | Según M5.3 | Denegado | Implementado + 4 |
| Consultar ficha, historial, evidencias | Policy `view` con proceso (R12) | Permitido | Permitido | Permitido | Permitido | Permitido | 4 |

Notas:

- Las filas 4–7 en «En ejecución + OK» quedan permitidas en la etapa 1 solo por las reglas de estado; la condición de
  autorización y actividad vinculada llega en la etapa 3. Hasta entonces se mantiene la brecha descrita en la sección 2.
- Una tarea completada solo admite consulta. Una tarea eliminada solo admite consulta y restauración.
- Toda denegación se comprueba **en la acción, dentro de la transacción y con la orden bloqueada**, además de en la
  interfaz, para que una ruta directa (`PATCH tareas-trabajo/{id}/avance`) no la eluda.

## 5. Definición del alcance autorizado

| Elemento | Dónde vive | Huella v1 (actual) | Decisión |
| --- | --- | --- | --- |
| Nombre, objetivo, descripción, fechas, área, supervisor, proceso, subárea, activo de la orden | `operaciones` | Sí | Se mantiene |
| Actividades (nombre, descripción, responsable, fechas, versión de catálogo) | `actividades` | Sí | Se mantiene: son los **trabajos ejecutables** autorizados (D1) |
| Alcance textual y modalidad del proyecto | `proyectos` | No | **Incluir en huella v2** (D2, etapa 5) |
| Entregables relevantes | `entregables_proyecto` | No | **Incluir en huella v2**; qué atributos son relevantes queda pendiente de validación técnica (D2) |
| Cantidades y unidades | No existen estructuradas | — | **Estructurar e incluir cuando sean relevantes** (D10, etapa 5) |
| Hitos | `hitos_proyecto` | No | Pendiente de validación técnica en la etapa 5 |
| Tareas M5 | `tareas` | No | Fuera (subdivisión) |
| Tareas nuevas de proyecto | `tareas_trabajo` | No | **Fuera de la huella**, pero **ejecutables solo dentro de una actividad autorizada** (D1) |
| Asignaciones de ejecutores y contratos | `asignaciones_ejecutor`, `contratos` | No | Fuera; los controlan M8.2/M8.3. El tipo de ejecución entra vía entregable en v2 |

## 6. Cambios que invalidan la autorización

**Invalidan hoy (v1, implementado):** agregar, cancelar o modificar una actividad (nombre, descripción, responsable,
fechas, versión de catálogo); cambiar nombre, objetivo, descripción, fechas, área, proceso, subárea, activo o
supervisor de la orden. **Incluye correcciones ortográficas** en esos campos (D9): no habrá excepciones automáticas.

**Invalidarán con v2 (acordado, etapa 5):** cambiar el alcance textual o la modalidad del proyecto; agregar, retirar
o modificar en sus atributos relevantes un entregable; cambiar cantidades estructuradas relevantes.

**No invalidan (administrativos):** crear, editar, vincular, reasignar, eliminar o restaurar tareas nuevas dentro de
una actividad autorizada (fecha dentro del período de la actividad); prioridad, notas, comentarios, evidencias,
avance, estados y reservas.

Mejora futura, fuera de este plan: un procedimiento de «corrección no material» con motivo, autorización y auditoría
(D9).

## 7. Comparación de alternativas

| Criterio | A. Tareas nuevas dentro de la huella | **B. Vincular cada tarea a una actividad autorizada** | C. Alcance del proyecto versionado y contrastado |
| --- | --- | --- | --- |
| Compatibilidad con M5 | Cambia `AutorizacionOrden::alcance` para leer otra tabla de otro módulo | Reutiliza `AutorizacionOrden::estado` sin cambiar la huella | Segundo comparador y reglas de coherencia |
| Proyectos existentes | Invalidación masiva sin huella versionada | Ninguna aprobación se invalida | Requiere versión inicial por proyecto |
| Integridad | Contenido libre como único dato | FK validada contra la orden central (patrón `entregables_proyecto.actividad_id`) | Otra fuente de verdad |
| Invalidación | Excesiva (erratas, reasignaciones) | Igual que M5: trabajo nuevo = actividad nueva | Configurable, con riesgo de discrepancias |
| Esquema | Versión de huella | Columna nullable `tareas_trabajo.actividad_id` | Tablas nuevas |
| Complejidad | Media | Baja–media | Alta |
| Duplicidad | No | No | Alta (duplica `versiones_proyecto`, hitos, entregables) |

Riesgo residual de B: el texto de una tarea podría describir trabajo ajeno a su actividad (el mismo que hoy con las
tareas M5). Se mitiga con R5, el período de la actividad, la auditoría, la recepción M5.4, la conformidad de
entregables y, en la etapa 5, el alcance ampliado.

## 8. Arquitectura acordada

**La Alternativa B es la arquitectura acordada funcionalmente (D1).** La huella v2 (D2) es un objetivo aprobado que se
diseñará por separado; no forma parte de las etapas 1–4.

Componentes previstos (no implementados):

1. `tareas_trabajo.actividad_id` (nullable, FK a `actividades`, `restrictOnDelete`, índice). Validación con filas
   bloqueadas: la actividad pertenece a `proyecto->operacion_id`, no está cancelada ni completada al vincular, y la
   fecha prevista cae en su período. Si existe un entregable con esa actividad, la ficha lo muestra sin duplicar el
   vínculo. Las tareas de mantenimiento dejan la columna en nulo (etapa 2).
2. Un único punto de decisión, `App\Queries\Proyectos\EjecucionTareaProyecto::impedimento()`, que combina estado de la
   orden, actividad vinculada y `AutorizacionOrden::estado() === Aprobada`. Lo usan `GestionTareasTrabajo::avanzar`
   (en la transacción, con orden → actividad → tarea bloqueadas) y las vistas, con el mismo mensaje. No se reimplementa
   la huella (etapa 3).
3. Correcciones de seguridad independientes del esquema: proceso en `reasignar`, sin avance con orden terminal, sin
   reapertura ordinaria, sin evidencia nueva sobre tareas completadas (etapa 1).
4. Historial de evidencias, independencia del aprobador, acceso por proceso y bloqueo En revisión (etapa 4).
5. Huella v2 versionada y cantidades estructuradas (etapa 5, con revisión técnica previa).

Justificación: M5 ya separa alcance (actividades, en la huella) de subdivisión (tareas, fuera de ella) y aplica el
bloqueo en las acciones; `entregables_proyecto.actividad_id` ya ancla el cronograma a la orden central;
`PresentarEntregable` ya exige Aprobada en proyectos. B extiende ese patrón sin tocar la huella, sin invalidar
aprobaciones y sin duplicar registros.

## 9. Compatibilidad histórica

- **Aprobaciones vigentes**: las etapas 1–4 no cambian `alcance()` ni `huella()`; ninguna se invalida.
- **Tareas existentes de proyecto** (sin `actividad_id`): se conservan con su historia; consultables, editables y
  vinculables, pero no ejecutables hasta vincularlas (etapa 3). Las completadas no se tocan.
- **Evidencias existentes**: la referencia actual (`evidencia_ruta`/`evidencia_nombre`) se conserva y se incorpora como
  primer elemento del historial en la etapa 4, sin mover ni borrar archivos.
- **Proyectos cancelados y finalizados**: solo consulta; sin migración de datos.
- **SinControl (D3)**: no se modifican datos. Antes de la etapa 3 se identificarán, con una consulta de solo lectura
  autorizada, las órdenes de proyecto SinControl (sin solicitudes y ya iniciadas; previsiblemente solo datos cargados
  por seeders o importaciones) y sus tareas pendientes o en progreso. **Corrección**: M5.3 **rechaza** hoy solicitar
  autorización para una orden SinControl («no requiere solicitarla»); la regularización necesita el procedimiento
  propuesto en la **sección 16** (pendiente de implementación). Mientras tanto, la ejecución de tareas queda bloqueada
  y la consulta disponible.
- **Proyectos en ejecución con aprobación vigente**: el gestor vincula las tareas pendientes a actividades antes de
  continuar. Se medirá el volumen (solo lectura y con autorización) antes de activar la etapa 3.
- **Huella v2 (etapa 5)**: diseño versionado previsto, por ejemplo `solicitudes_autorizacion.version_huella` (1 para
  las existentes) y comparación con el algoritmo de la versión de cada solicitud. Las aprobaciones v1 siguen vigentes
  hasta su siguiente cambio material; toda solicitud nueva nace en v2, de modo que las órdenes nuevas no eluden v2.
  Pendiente de validación técnica.
- Migraciones: solo ampliaciones (columnas nullable, tablas nuevas); sin poblar `actividad_id` automáticamente salvo
  correspondencias revisadas. Su aplicación sobre datos existentes requiere revisión y autorización separadas.

## 10. Proyectos internos, externos e híbridos

- La autorización controla **los trabajos del proyecto, los ejecute quien los ejecute**: el vínculo es con la
  actividad, no con el ejecutor.
- **Interna**: tareas con responsable interno vinculadas a actividades; entregables `interna`.
- **Externa**: el proveedor **no necesita cuenta de Operador**. Su trabajo se registra como hoy por entregables
  `externa`, asignaciones con proveedor y contrato, presentaciones y conformidad (`PresentarEntregable`,
  `DecidirPresentacion`). Una tarea nueva en un trabajo externo representa la **supervisión o verificación interna**,
  vinculada a la misma actividad que el entregable.
- **Mixta**: cada actividad puede tener entregables internos y externos; las tareas cuelgan de la actividad y heredan
  su control. La verificación de resultados sigue en la conformidad de entregables y la recepción M5.4.
- La modalidad entrará en la huella con v2 (D2). No se cambia M8.2/M8.3 ni las facultades contractuales.

## 11. Seguridad y permisos

- Cuatro roles sin cambios; ningún permiso nuevo ni ampliado.
- Policies (`TareaTrabajoPolicy`, `ProyectoPolicy`, `OperacionPolicy`) deciden quién; la autorización técnica, si se
  puede ejecutar ahora. Se exigen ambos, en la acción y con filas bloqueadas (R14).
- **Acceso por proceso (D8)**: `scopeVisiblePara`, `TareaTrabajoPolicy::view/avanzar` y la descarga de evidencias
  exigirán el proceso vigente; el responsable sin proceso pierde el acceso operativo, y su participación queda en
  `responsable_id`, `eventos_mantenimiento` y el historial de evidencias, consultables por Supervisores y Auditores
  autorizados.
- **Independencia (D7)**: `OperacionPolicy::decidirAutorizacion` excluirá también a los responsables de tareas nuevas
  del proyecto, además de las exclusiones M5 actuales.
- El estado de autorización solo se muestra a quien puede ver la tarea o el proyecto; un ID ajeno de actividad u orden
  se rechaza con un error genérico, sin revelar su existencia.
- Evidencias en archivos privados (`ArchivosPrivados`), con descarga autorizada.

## 12. Riesgos

| Riesgo | Mitigación |
| --- | --- |
| Obras en curso bloqueadas al activar la etapa 3 | Medición previa; vinculación por el gestor; mensajes con acción siguiente |
| Tarea describe trabajo fuera de su actividad | R5, período de la actividad, auditoría, recepción, conformidad y v2 |
| Carrera entre cambio de alcance y ejecución | Bloqueo orden → actividad → tarea y evaluación dentro de la transacción |
| Invalidación masiva al introducir v2 | Huella versionada por solicitud (etapa 5) |
| Pérdida de evidencias antes de la etapa 4 | Etapa 1 impide evidencias sobre completadas; en tareas abiertas la sustitución persiste hasta la etapa 4 (riesgo aceptado temporalmente, pendiente de validación) |
| Bloqueo de proyectos SinControl | Identificación previa y regularización por solicitud de autorización |
| Responsable pierde el proceso y conserva datos | Etapa 1 (reasignar) y etapa 4 (consulta y evidencias) |
| Erratas invalidan autorizaciones | Aceptado (D9); mejora futura fuera de plan |

## 13. Pruebas necesarias

Por etapa, por HTTP (`tareas-trabajo.*`) salvo indicación:

**Etapa 1** (`CrudTareasFase2Test` o archivo nuevo):

1. Reasignar a usuario sin el proceso: rechazado; con el proceso: permitido.
2. Orden finalizada y cancelada: el responsable y el gestor no avanzan; consulta permitida.
3. Completada → pendiente/en progreso por avance: rechazado sin escrituras.
4. Evidencia sobre tarea completada: rechazada; la evidencia existente se conserva.
5. Tareas de mantenimiento: comportamiento intacto (`MantenimientosTareasFase1Test`).

**Etapa 2**:

6. Crear y editar con actividad de la orden central: permitido; sin actividad: permitido (planificación).
7. Actividad de otra orden, cancelada, completada o fuera de período: rechazada con error genérico.
8. Tareas históricas sin actividad: consultables y vinculables.
9. Tareas de mantenimiento con `actividad_id`: rechazado.

**Etapa 3** (`tests/Feature/Proyectos/TareasProyectoAutorizacionTest.php`):

10. Proyecto nuevo sin autorización: crear permitido; iniciar, avance, evidencia y completar denegados sin escrituras.
11. Autorización vigente: tarea vinculada a actividad en ejecución se inicia y completa.
12. Tarea nueva dentro de actividad aprobada: la autorización sigue Aprobada.
13. Actividad nueva (amplía el alcance): Desactualizada y bloqueo de todas las tareas.
14. Cambio administrativo en tareas: autorización sigue Aprobada.
15. Pendiente, Devuelta, Rechazada, Desactualizada: bloqueo con su mensaje.
16. Reautorización: se continúa; los avances previos se conservan.
17. Tarea sin actividad: no ejecutable.
18. Orden de proyecto SinControl: no ejecutable; regularización por solicitud y aprobación.
19. Operador responsable con el proceso: avanza solo con OK; operador o supervisor de otra área: denegado.
20. Proyecto interno, externo y mixto: el control no depende de la modalidad; entregables siguen en `PresentarEntregable`.
21. Concurrencia: cambio de alcance y completar en paralelo nunca completa con autorización desactualizada (en SQLite
    como prueba del orden de bloqueos; validar en el motor de producción).
22. Compatibilidad: `AutorizacionOrdenesTest` y pruebas de actividades y tareas M5 sin cambios.

**Etapa 4**:

23. Varias evidencias por tarea: todas consultables y descargables por quien tiene acceso; ninguna se pierde.
24. Evidencia histórica migrada como primer elemento.
25. Responsable de tarea nueva no puede aprobar la orden; restricciones M5 intactas.
26. Responsable que pierde el proceso: sin ficha, avance ni descarga; Supervisor y Auditor autorizados ven el historial.
27. Orden En revisión: crear, editar, reasignar, eliminar y restaurar denegados; consulta permitida; tras devolución
    a ejecución, permitidos.

**Etapa 5**: compatibilidad v1/v2, cambios de alcance/modalidad/entregables/cantidades que invalidan, aprobaciones v1
vigentes sin invalidación masiva, solicitudes nuevas siempre en v2. Se detallarán tras la revisión técnica.

## 14. Plan de implementación por etapas

Cada etapa es independiente, se entrega con sus pruebas y requiere autorización expresa para comenzar.

**Etapa 1 — Correcciones de seguridad** (sin esquema)

- `GestionTareasTrabajo::reasignar`: responsable activo con el proceso del proyecto.
- `TareaTrabajoPolicy::avanzar`: denegar con orden Finalizada o Cancelada.
- `GestionTareasTrabajo::avanzar`: prohibir salir de `completada` y adjuntar evidencia a tareas completadas.
- Pruebas 1–5.
- Archivos: `app/Actions/Mantenimientos/GestionTareasTrabajo.php`, `app/Policies/TareaTrabajoPolicy.php`, vistas de
  la ficha (ocultar o deshabilitar con motivo), pruebas.

**Etapa 2 — Vinculación con actividades M5**

- Migración aditiva `tareas_trabajo.actividad_id` (nullable, FK, índice); relación `TareaTrabajo::actividad()`.
- Validaciones de pertenencia, estado y fechas con filas bloqueadas en `crearEnProyecto` y `actualizar`.
- Selección de actividad en el formulario (`OpcionesTareaTrabajo`, Form Requests, vistas `tareas-trabajo/*`).
- Compatibilidad con tareas históricas; ajuste del seeder demo para vincular tareas.
- Pruebas 6–9.

**Etapa 3 — Control de autorización**

- Query `App\Queries\Proyectos\EjecucionTareaProyecto`.
- Bloqueo de inicio, avance, evidencia y finalización en `GestionTareasTrabajo::avanzar`, dentro de la transacción.
- Mensajes y estado en ficha, listado y ficha de proyecto.
- Identificación previa (solo lectura, autorizada) de proyectos SinControl y tareas afectadas.
- Pruebas 10–22.

**Etapa 4 — Trazabilidad y segregación**

- Historial de evidencias (tabla aditiva; migrar la referencia existente como primer elemento).
- `OperacionPolicy::decidirAutorizacion`: excluir responsables de tareas nuevas del proyecto.
- Acceso por proceso en `scopeVisiblePara`, `TareaTrabajoPolicy` y descarga de evidencias.
- Bloqueo de planificación con orden En revisión.
- Pruebas 23–27.

**Etapa 5 — Alcance ampliado** (requiere revisión técnica independiente antes de implementarse)

- Huella v2 versionada (`version_huella` u otro mecanismo validado) en `AutorizacionOrden`.
- Alcance textual, modalidad y entregables relevantes.
- Cantidades y unidades estructuradas cuando corresponda.
- Protección de autorizaciones históricas.

Fuera del plan: procedimiento de corrección de tareas completadas (D4) y de corrección no material (D9).

## 15. Decisiones

### 15.1 Decisiones acordadas funcionalmente (D1–D10)

Acordadas en la sesión de diseño; **no implementadas** y **pendientes de ratificación institucional formal**.

| # | Decisión | Reflejo en el documento |
| --- | --- | --- |
| D1 | Alternativa B: toda tarea de proyecto se vincula a una actividad vigente de la orden central antes de ejecutarse; opcional en planificación; sin fusión con tareas M5 | R2, R5; secciones 4, 5, 8; etapas 2–3 |
| D2 | Huella v2 con alcance textual, modalidad y entregables relevantes, versionada; no en la primera fase | Secciones 5, 6, 9; etapa 5 |
| D3 | Proyectos nuevos exigen autorización expresa; SinControl no exime; históricos sin alteraciones automáticas, casos especiales identificados y regularizados | R9; sección 9; etapa 3 |
| D4 | Sin reapertura ordinaria de completadas; procedimiento específico futuro | R7; etapa 1 |
| D5 | Historial de evidencias por tarea, sin pérdida de referencias; completadas íntegras | R8; etapas 1 y 4 |
| D6 | Orden En revisión: sin cambios ordinarios de planificación; corrección por devolución autorizada; consulta permitida | R10; matriz; etapa 4 |
| D7 | El responsable de una tarea nueva no aprueba la orden central; se conservan las reglas M5 | R11; sección 11; etapa 4 |
| D8 | Sin acceso operativo sin proceso; participación histórica conservada; consulta por Supervisores y Auditores autorizados | R12; sección 11; etapas 1 y 4 |
| D9 | Toda modificación de elementos de la huella invalida, incluso ortográfica; sin excepciones automáticas | R13; sección 6 |
| D10 | Cantidades y unidades estructuradas, parte del alcance cuando sean relevantes; sin esquema ahora | R16; sección 5; etapa 5 |

### 15.2 Decisiones técnicas pendientes de validación

1. Atributos de entregables y, en su caso, hitos que forman parte de la huella v2; mecanismo de versión de huella.
2. Modelo de cantidades y unidades (dónde viven: actividad, entregable o tabla propia) y criterio de relevancia.
3. Si una tarea puede vincularse a una actividad Pendiente (no iniciada) o solo a actividades vigentes de cualquier
   estado no terminal; y qué ocurre con tareas abiertas si su actividad se cancela o completa.
4. Si el responsable de la tarea debe coincidir con el responsable de la actividad o basta con el acceso al proceso.
5. Alcance de D7: tareas vigentes únicamente o también eliminadas/completadas.
6. Tratamiento provisional de la sustitución de evidencias en tareas abiertas entre las etapas 1 y 4.
7. Resultado de la identificación de proyectos SinControl (solo lectura, consulta en 16.9) y ratificación de R-1 a R-7
   (sección 16.15) antes del despliegue de las etapas 1–3.
8. Diseño del procedimiento futuro de corrección de tareas completadas (D4) y de corrección no material (D9).

## 16. Regularización de órdenes de proyecto SinControl (propuesta pendiente de implementación)

> **Estado: propuesta.** Nada de esta sección está implementado. Requiere ratificar las decisiones de 16.10 antes de
> programar y, antes del despliegue de las etapas 1–3, ejecutar con autorización la consulta de solo lectura de 16.9.

### 16.1 Cómo se determina hoy «SinControl» (implementado)

- `AutorizacionOrden::estado()` deriva el estado de la **última solicitud técnica** (`solicitudes_autorizacion`,
  `tipo = 'tecnica'`). Sin ninguna solicitud técnica: **SinControl** si la orden está En ejecución, En revisión o
  Finalizada; **SinSolicitar** si está en Borrador o Planificada (también Cancelada). No interviene la fecha.
- Las solicitudes presupuestarias no cuentan: una orden con solo solicitudes presupuestarias e iniciada es SinControl.
- Es un estado **derivado y transitorio**: la primera solicitud técnica que se registre lo elimina para siempre (la
  orden pasa a Pendiente y desde ese momento sigue el ciclo M5.3 normal).

### 16.2 Por qué M5 rechaza solicitar autorización (implementado)

`SolicitarAutorizacion::registrar()`, con la orden bloqueada, calcula el estado y lanza
«La orden se inició antes del control de autorizaciones y no requiere solicitarla.» cuando es SinControl. El motivo de
diseño (M5.3): SinControl representa órdenes iniciadas antes de existir el control, que **conservan su comportamiento
anterior** — `impedimentoParaContinuar()` admite Aprobada **y SinControl**, de modo que sus actividades y tareas M5,
recursos, recepción y cierre siguen funcionando. Pedir autorización las haría pasar a Pendiente y bloquearía su
continuación M5 hasta la decisión; M5.3 lo evitó rechazando la solicitud.

La etapa 3 aplica a las tareas de proyecto el criterio estricto de `PresentarEntregable` (R9: SinControl no exime). Sin
un camino de regularización, el proyecto queda **bloqueado de forma permanente** para tareas nuevas. Por eso la
sección 9 (que suponía que M5.3 admitía la solicitud) se corrige con esta propuesta.

### 16.3 Estados admitidos hoy para solicitar, decidir y actualizar (implementado)

| Acción | Condiciones |
| --- | --- |
| Solicitar (`SolicitarAutorizacion` + `OperacionPolicy::solicitarAutorizacion`) | Orden no terminal; quien gestiona la orden; estado operativo en `ESTADOS_SOLICITABLES` (Planificada, En ejecución, En revisión); no Pendiente vigente, no Aprobada vigente, **no SinControl**, no Rechazada con la misma huella; planificación verificada (`VerificarPlanificacion`). Orden bloqueada; numeración única `(operacion_id, tipo, numero)`; una pendiente desactualizada se marca Sustituida. |
| Decidir (`DecidirAutorizacion` + `decidirAutorizacion`) | Orden no terminal; permiso `operaciones.autorizar` (solo Supervisor); aprobador designado y supervisor del área; acceso al proceso; no supervisor a cargo ni responsable de actividades de la orden; no el solicitante; solicitud última, Pendiente y con **la misma huella** que el alcance vigente. Orden bloqueada; actualización condicionada (`whereNull('decidida_por_id')`). La decisión no cambia el estado operativo. |
| Desactualizar | Automático: cualquier cambio de la huella (orden o actividades vigentes) convierte Aprobada/Pendiente en Desactualizada. |

### 16.4 Qué órdenes existen realmente en esa situación (análisis del código)

- `CrearProyecto` crea **siempre** una orden nueva en Borrador (rechaza si no es recién creada o no es Borrador), y la
  tabla `proyectos` (2027-04) es **posterior** a M5.3 (2026-12). Planificada → En ejecución exige autorización
  técnica Aprobada (`impedimentoParaIniciar`). **Por la aplicación ninguna orden de proyecto puede llegar a SinControl**.
- Los seeders de demostración crean proyectos con `CrearProyecto` y no fuerzan el estado de sus órdenes (solo
  cambian el estado de mantenimientos).
- Por tanto, una orden de proyecto SinControl solo puede proceder de **escrituras fuera de la aplicación** (SQL
  manual, importación, restauración de datos de otra rama, pruebas manuales en el entorno) o de un defecto no
  identificado. La consulta 16.9 lo confirmará; **lo esperable es cero casos**. Si aparecen, deben revisarse uno por uno
  antes de regularizarlos: una orden SinControl con un cambio de estado auditado por la aplicación
  (`operacion.estado_cambiado` hacia En ejecución) es una **anomalía**, no una orden histórica legítima.
- La fecha de creación no se usa como criterio: la combinación «tiene proyecto + iniciada + sin solicitudes técnicas»
  ya distingue estas órdenes de las órdenes nuevas que solo están **SinSolicitar** (Borrador/Planificada), que siguen el
  flujo ordinario de solicitud.

### 16.5 Criterio exacto propuesto

Una orden **admite regularización** si, leída con la orden bloqueada, cumple a la vez:

1. Es orden central de un proyecto (`EXISTS proyectos.operacion_id = operaciones.id`).
2. Estado de autorización **SinControl** según `AutorizacionOrden::estado()` (sin solicitudes técnicas; ninguna fecha).
3. Estado operativo **En ejecución** (decisión R-2: En revisión no se regulariza hasta devolverse a ejecución;
   Finalizada/Cancelada nunca, son terminales).

**Necesita** regularización (prioridad para el informe previo al despliegue) la que además tiene trabajo pendiente:
tareas de proyecto no eliminadas y no completadas, o actividades M5 no terminales.

Órdenes M5 SinControl **sin proyecto**: **fuera del alcance**; conservan exactamente el comportamiento actual (la
solicitud se sigue rechazando con el mismo mensaje).

### 16.6 Alternativas comparadas

| Alternativa | Descripción | Valoración |
| --- | --- | --- |
| **A. Solicitud de regularización dentro de M5.3** (recomendada) | Permitir, solo con el criterio 16.5, que el gestor envíe una solicitud técnica ordinaria marcada como «regularización», con justificación obligatoria, decidida por el aprobador designado con las reglas actuales. | Reutiliza solicitud, huella, decisión, independencia, concurrencia, auditoría y avisos. Sin autorización paralela (R1). Cambio mínimo y localizado. Efecto colateral: mientras está Pendiente, M5 también bloquea la continuación de esa orden (decisión R-3). |
| B. Entidad o tabla propia de regularización | Aprobación separada para proyectos SinControl. | Duplica el motor de aprobaciones y contradice R1. Descartada. |
| C. Script o acción administrativa que inserte una solicitud Aprobada | Crear la aprobación por datos. | Autorización automática y aparentemente retroactiva, sin decisión de un aprobador. **Prohibida**. |
| D. Devolver la orden a Planificada | Reiniciar el ciclo. | La máquina de estados no lo admite (En ejecución → Planificada); alteraría historia y transiciones M5. Descartada. |
| E. Cancelar y recrear el proyecto | Abandonar la orden y crear otra. | Pierde continuidad (presupuesto, contratos, tareas, historia). Solo como último recurso manual, decidido caso a caso. |
| F. Excepción: tratar SinControl como aprobada para proyectos antiguos | Relajar R9. | Contradice D3 y la decisión funcional de esta tarea. Descartada. |

### 16.7 Procedimiento funcional (alternativa A)

1. **Detección**: la ficha de la orden y la del proyecto muestran «Regularización requerida» solo a quien puede
   consultar la orden; las tareas siguen mostrando su bloqueo (mensaje de la etapa 3 ajustado a «solicitar la
   regularización»).
2. **Preparación**: el supervisor que gestiona la orden revisa el alcance **que resta ejecutar**: cancela en M5 las
   actividades que ya no se ejecutarán, crea o ajusta las que faltan (R5), y vincula las tareas abiertas a actividades.
   La planificación debe superar `VerificarPlanificacion` (si una orden antigua no la supera, primero se corrige).
3. **Solicitud**: «Solicitar regularización» con **justificación obligatoria** (texto mínimo, p. ej. 20 caracteres)
   y una confirmación explícita: «La aprobación solo amparará el trabajo que se registre después de la decisión; los
   registros anteriores conservan su fecha y no quedan autorizados retroactivamente. Mientras la solicitud esté
   pendiente, la ejecución de la orden queda detenida.» Se crea la solicitud n.º 1 (tipo técnica, Pendiente) con la
   huella y la copia del alcance vigente y `naturaleza = regularizacion`.
4. **Revisión y decisión**: el aprobador designado del área (mismas condiciones que 16.3; nunca el solicitante, el
   supervisor a cargo ni un responsable de actividades) ve la marca «Regularización», la justificación y la situación
   registrada al solicitar (actividades por estado y tareas abiertas/completadas/sin actividad). Aprueba, devuelve o
   rechaza con motivo. **No hay aprobación automática** ni plazo que la conceda.
5. **Después**: Aprobada → las tareas vinculadas a actividades En ejecución pueden ejecutarse (etapa 3 sin cambios).
   Devuelta/Rechazada → sigue bloqueada; se corrige y se reenvía (el ciclo ordinario M5.3). Cualquier cambio posterior
   del alcance desactualiza la aprobación como en cualquier orden.
6. **Auditoría**: `operacion.autorizacion_solicitada` con `autorizacion: sin_control → pendiente`,
   `solicitud_naturaleza: regularizacion` y la situación resumida (solo recuentos, sin textos ni datos personales);
   `operacion.autorizacion_decidida` como hoy, con la naturaleza. Aviso a los decisores después del commit, como hoy.

**No retroactividad**: la solicitud registra el instante de solicitud y la decisión su `decidida_at`; los avances,
evidencias y eventos anteriores conservan su fecha y se presentan como «anteriores a la regularización». La aprobación
no modifica ni «convalida» registros previos y la etapa 3 ya solo controla escrituras nuevas.

### 16.8 Cambios mínimos previstos (no implementados)

| Archivo | Cambio |
| --- | --- |
| Migración nueva (ampliación) | `solicitudes_autorizacion.naturaleza` `string(20)` nullable (null = ordinaria). Sin poblar datos; `down()` que se niegue si hay regularizaciones. |
| `app/Enums/NaturalezaSolicitudAutorizacion.php` (nuevo) | `Ordinaria`, `Regularizacion` con etiquetas. |
| `app/Queries/Proyectos/RegularizacionOrdenProyecto.php` (nuevo) | `admite(Operacion)`, `necesita(Operacion)` y `situacion(Operacion)` (recuentos) según 16.5. |
| `app/Actions/Operaciones/SolicitarAutorizacion.php` | Rama SinControl: si `admite()` y la solicitud declara regularización, exigir justificación y registrar `naturaleza`; en otro caso, el rechazo actual **idéntico**. Auditoría con naturaleza y situación. |
| `app/Http/Requests/Operaciones/SolicitarAutorizacionSolicitud.php` | Campo `regularizacion` (aceptado) y justificación obligatoria cuando se declara. |
| `app/Models/SolicitudAutorizacion.php` | Cast de `naturaleza`; `esRegularizacion()`. |
| `app/Actions/Seguridad/RegistrarAuditoria.php` | Añadir `solicitud_naturaleza` y `regularizacion` (recuentos) a la lista permitida de `operacion`. |
| `app/Actions/Operaciones/DecidirAutorizacion.php` | Sin cambio de reglas; solo incluir la naturaleza en la auditoría. |
| `app/Queries/Proyectos/EjecucionTareaProyecto.php` | Mensaje SinControl: «… debe solicitar la regularización de la autorización técnica …». |
| `resources/views/operaciones/partials/autorizacion.blade.php` | Aviso, botón y formulario de regularización (confirmación y justificación); marca «Regularización» en el historial. |
| `resources/views/obra-proyecto/show.blade.php` | Aviso «Regularización requerida» y enlace a la orden para quien la gestiona. |
| `OperacionPolicy`, rutas, `AutorizacionOrden` (alcance, huella, estados), `CambiarEstadoOperacion` | **Sin cambios**. La regularización usa la ruta existente `operaciones.autorizaciones.store`. |
| `docs/RELACION_PROYECTOS_ORDENES_TAREAS.md`, `docs/ARQUITECTURA_SIGO.md` (M5.3) | Documentar la excepción acotada a la regla «SinControl no requiere solicitarla». |

### 16.9 Verificación previa al despliegue (consulta de solo lectura, no ejecutada)

Ejecutar **solo con autorización expresa**, en modo lectura, sobre `sigo-pruebas` (nunca sobre el SIGO original).
SQL portable (MySQL/Percona y SQLite); sin nombres, descripciones ni datos personales: solo identificadores, códigos,
estados y recuentos. La columna `actividad_id` solo existe tras la migración de la etapa 2: antes de aplicarla, toda
tarea de proyecto cuenta como «sin actividad» (usar la variante A); después, la variante B.

```sql
-- Variante A (antes de la migración de la etapa 2). Solo lectura.
-- Órdenes centrales de proyecto SinControl: iniciadas (en_ejecucion, en_revision, finalizada) y sin solicitudes técnicas.
SELECT
    p.id     AS proyecto_id,
    p.codigo AS proyecto_codigo,
    o.id     AS orden_id,
    o.codigo AS orden_codigo,
    o.estado AS orden_estado,
    o.area_id,
    o.proceso_id,
    (SELECT COUNT(*) FROM solicitudes_autorizacion s WHERE s.operacion_id = o.id AND s.tipo = 'tecnica')        AS solicitudes_tecnicas,
    (SELECT COUNT(*) FROM solicitudes_autorizacion s WHERE s.operacion_id = o.id AND s.tipo = 'presupuestaria') AS solicitudes_presupuestarias,
    (SELECT COUNT(*) FROM tareas_trabajo t WHERE t.proyecto_id = p.id AND t.deleted_at IS NULL AND t.estado = 'pendiente')   AS tareas_pendientes,
    (SELECT COUNT(*) FROM tareas_trabajo t WHERE t.proyecto_id = p.id AND t.deleted_at IS NULL AND t.estado = 'en_progreso') AS tareas_en_progreso,
    (SELECT COUNT(*) FROM tareas_trabajo t WHERE t.proyecto_id = p.id AND t.deleted_at IS NULL AND t.estado = 'completada')  AS tareas_completadas,
    (SELECT COUNT(*) FROM tareas_trabajo t WHERE t.proyecto_id = p.id AND t.deleted_at IS NOT NULL)                          AS tareas_eliminadas,
    (SELECT COUNT(*) FROM tareas_trabajo t WHERE t.proyecto_id = p.id AND t.deleted_at IS NULL)                              AS tareas_sin_actividad,
    (SELECT COUNT(*) FROM actividades a WHERE a.operacion_id = o.id AND a.estado IN ('pendiente', 'en_ejecucion'))           AS actividades_abiertas,
    (SELECT COUNT(*) FROM actividades a WHERE a.operacion_id = o.id AND a.estado = 'completada')                             AS actividades_completadas,
    (SELECT COUNT(*) FROM eventos_auditoria e
        WHERE e.entidad_tipo = 'operacion' AND e.entidad_id = o.id AND e.accion = 'operacion.estado_cambiado')               AS cambios_estado_auditados
FROM proyectos p
JOIN operaciones o ON o.id = p.operacion_id
WHERE o.estado IN ('en_ejecucion', 'en_revision', 'finalizada')
  AND NOT EXISTS (SELECT 1 FROM solicitudes_autorizacion s WHERE s.operacion_id = o.id AND s.tipo = 'tecnica')
ORDER BY o.estado, p.id;

-- Variante B (después de la migración de la etapa 2): sustituir la columna tareas_sin_actividad por
--   (SELECT COUNT(*) FROM tareas_trabajo t
--       WHERE t.proyecto_id = p.id AND t.deleted_at IS NULL AND t.actividad_id IS NULL) AS tareas_sin_actividad,

-- Contexto (solo lectura): órdenes de proyecto por estado operativo y existencia de solicitud técnica.
SELECT o.estado AS orden_estado,
       CASE WHEN EXISTS (SELECT 1 FROM solicitudes_autorizacion s WHERE s.operacion_id = o.id AND s.tipo = 'tecnica')
            THEN 'con_solicitud_tecnica' ELSE 'sin_solicitud_tecnica' END AS situacion,
       COUNT(*) AS ordenes
FROM proyectos p
JOIN operaciones o ON o.id = p.operacion_id
GROUP BY o.estado,
         CASE WHEN EXISTS (SELECT 1 FROM solicitudes_autorizacion s WHERE s.operacion_id = o.id AND s.tipo = 'tecnica')
              THEN 'con_solicitud_tecnica' ELSE 'sin_solicitud_tecnica' END
ORDER BY o.estado;
```

Interpretación:

- **0 filas** en la primera consulta: no hay proyectos SinControl; las etapas 1–3 pueden desplegarse sin
  regularización (el procedimiento se implementa igualmente si se ratifica, como salvaguarda).
- Filas con `cambios_estado_auditados > 0`: anomalía (la aplicación no puede iniciar una orden de proyecto sin
  aprobación). Revisar el origen antes de cualquier acción.
- En ejecución con tareas o actividades abiertas: **necesitan** regularización antes de continuar trabajos.
- En revisión o finalizadas: no se ejecutan tareas; quedan en consulta (16.10, R-2).
- `tareas_sin_actividad` dimensiona la vinculación manual previa (etapa 2), aplicable también a proyectos con
  autorización vigente.

### 16.10 Comportamiento por tipo de proyecto histórico (con la propuesta)

| Situación | Comportamiento |
| --- | --- |
| SinControl finalizada o cancelada | Solo consulta; sin cambios ni regularización. |
| SinControl en revisión | Recepción y cierre M5 como hoy (SinControl admitido por M5). Tareas de proyecto no ejecutables (tampoco lo serían por estar en revisión). Si se devuelve a ejecución, se regulariza. |
| SinControl en ejecución sin tareas ni actividades abiertas | M5 continúa como hoy (puede enviarse a revisión). No necesita regularizar salvo que se planifique trabajo nuevo de tareas. |
| SinControl en ejecución con tareas abiertas | Tareas bloqueadas (etapa 3) hasta regularizar; historial intacto; tras aprobar, vincular y continuar. |
| SinControl con tareas solo completadas | Se conservan íntegras; no se reabren (D4); no requieren nada. |
| Orden M5 SinControl sin proyecto | Exactamente igual que hoy. |
| Orden de proyecto con solicitudes (cualquier estado) | No es SinControl; ciclo M5.3 ordinario, sin cambios. |

### 16.11 Concurrencia, permisos y cambios de alcance

- La solicitud bloquea la orden y la última solicitud técnica (como hoy): dos regularizaciones simultáneas no
  obtienen dos solicitudes (índice único por número y comprobación de Pendiente vigente). El criterio 16.5 se evalúa
  con la orden bloqueada.
- Solo quien gestiona la orden solicita (`solicitarAutorizacion`); solo un aprobador designado independiente decide.
  Administrador y Auditor no solicitan ni deciden; los usuarios sin el proceso no ven el aviso.
- Si el alcance cambia mientras está pendiente, la decisión se rechaza por huella distinta y la solicitud queda
  Desactualizada: hay que reenviarla (sin aprobar una versión anterior).
- El avance de tareas (etapa 3) bloquea la orden primero: no se ejecuta trabajo entre la decisión y su comprobación.
- Una vez enviada la primera solicitud, la orden **nunca vuelve** a SinControl (estado derivado de la última solicitud).

### 16.12 Impacto en autorizaciones M5 existentes

Ninguna solicitud existente cambia; la huella, el alcance y los estados de `AutorizacionOrden` no se modifican; las
órdenes con solicitudes siguen igual. El único cambio de comportamiento es que una orden de proyecto SinControl en
ejecución **puede** (no debe automáticamente) recibir su primera solicitud técnica; a partir de entonces queda bajo el
control M5.3 completo, también para sus actividades M5 (efecto buscado: «sujetar la ejecución posterior al control»).

### 16.13 Pruebas necesarias

1. SinControl de proyecto en ejecución: solicitud de regularización con justificación → Pendiente, `naturaleza`
   registrada, auditoría `sin_control → pendiente` con recuentos, aviso a decisores.
2. Sin justificación o sin confirmación: rechazada, sin solicitud ni auditoría.
3. Orden M5 SinControl sin proyecto: rechazo idéntico al actual (mensaje, sin escrituras).
4. Proyecto SinControl en revisión, finalizado o cancelado: rechazada.
5. Proyecto SinSolicitar (borrador/planificada): flujo ordinario, sin marca de regularización.
6. Aprobación por aprobador designado → tareas vinculadas en actividades En ejecución se ejecutan; antes, bloqueadas.
7. Devolución y rechazo → siguen bloqueadas; reenvío ordinario.
8. Independencia: solicitante, supervisor a cargo, responsable de actividad, Administrador, Auditor y supervisor de
   otra área no deciden (403/validación).
9. Cambio de alcance durante la solicitud pendiente → decisión rechazada; Desactualizada; reenvío.
10. Dos solicitudes concurrentes → una sola solicitud n.º 1.
11. No retroactividad: avances, evidencias y eventos anteriores sin cambios (atributos idénticos) tras aprobar.
12. M5 de la orden: continuar bloqueado mientras está Pendiente y permitido al aprobar (comportamiento acordado en R-3).
13. Huella y estado de autorización de otras órdenes sin cambios; ninguna regularización automática por consultar.
14. Interfaz: aviso solo para usuarios con la orden a su alcance; sin hashes ni nombres de clases.

### 16.14 Riesgos

- **Seguridad**: abrir una puerta a «autoaprobación» si se relajan las reglas de decisión → no se tocan (16.3).
  Regularización usada para legitimar trabajo anterior → texto de confirmación, marca visible y fechas conservadas.
- **Operativo**: al solicitar, M5 detiene también la orden (actividades, recursos, recepción) hasta la decisión;
  conviene coordinar con el aprobador (R-3).
- **Compatibilidad**: el cambio en `SolicitarAutorizacion` debe limitarse estrictamente a órdenes con proyecto; una
  condición más amplia alteraría órdenes M5 históricas.
- **Datos**: órdenes antiguas pueden no superar `VerificarPlanificacion` (supervisor inactivo, responsables sin el
  proceso); se corrigen por las pantallas M5 antes de solicitar.
- **SQLite**: las pruebas no validan el bloqueo de filas del motor de producción.

### 16.15 Decisiones que deben ratificarse

| N.º | Decisión | Propuesta |
| --- | --- | --- |
| R-1 | Adoptar la alternativa A (solicitud técnica marcada como regularización, mismo aprobador y reglas). | Sí. |
| R-2 | Estados regularizables: solo En ejecución (En revisión tras devolverse a ejecución). | Sí. |
| R-3 | Aceptar que, al enviarse la regularización, M5 bloquee la continuación de toda la orden hasta la decisión. | Sí (es el efecto del control); alternativa sería cambiar `AutorizacionOrden`, descartado. |
| R-4 | Justificación mínima y texto de confirmación de no retroactividad. | 20 caracteres; texto de 16.7. |
| R-5 | Tratamiento de anomalías (SinControl con cambios de estado auditados): revisión manual caso a caso, sin regularización hasta aclarar su origen. | Sí. |
| R-6 | Si la consulta 16.9 devuelve 0 filas, ¿se implementa igualmente el procedimiento antes del despliegue o se despliegan las etapas 1–3 y se implementa después? | Desplegar sin esperar si hay 0 filas; implementar el procedimiento como salvaguarda en una entrega posterior. |
| R-7 | Ampliación del esquema (`naturaleza`) frente a guardar la marca solo en auditoría/observaciones. | Columna nueva (consultable y visible en el historial). |

## Mensajes propuestos para la interfaz

Sin referencias a huellas, clases ni policies. Cada bloqueo muestra estado, motivo, acción siguiente y quién actúa.

| Situación | Mensaje |
| --- | --- |
| Sin solicitar / borrador | «Este proyecto todavía no tiene autorización técnica. Puedes planificar tareas; para ejecutarlas, el supervisor del proyecto debe enviarlo a autorización.» |
| Pendiente | «La autorización técnica está pendiente de decisión del aprobador del área. Los trabajos se podrán ejecutar cuando sea aprobada.» |
| Desactualizada | «Este proyecto necesita una nueva autorización antes de continuar los trabajos: su alcance cambió después de aprobarse. El supervisor del proyecto debe solicitarla de nuevo.» |
| Devuelta | «La autorización fue devuelta para corregir la planificación. El supervisor del proyecto debe ajustarla y reenviarla.» |
| Rechazada | «La autorización técnica fue rechazada. No se pueden ejecutar trabajos de este proyecto con el alcance actual.» |
| Proyecto sin control previo | «Este proyecto no tiene una autorización técnica registrada. El supervisor del proyecto debe solicitarla para continuar los trabajos.» |
| Regularización requerida (propuesta, sección 16) | «Este proyecto se inició sin autorización técnica registrada. Para continuar los trabajos, el supervisor debe solicitar su regularización; la aprobación solo amparará el trabajo posterior a la decisión.» |
| Sin actividad vinculada | «Esta tarea aún no pertenece a un trabajo autorizado. Vincúlala a una actividad del proyecto para poder ejecutarla.» |
| Orden En revisión | «El proyecto está en revisión: la planificación no se puede modificar. Para cambiarla, el supervisor debe devolverlo a ejecución con motivo.» |
| Tarea completada | «La tarea está completada y no se puede reabrir desde aquí.» |
| Orden finalizada/cancelada | «El proyecto está finalizado/cancelado: sus tareas solo pueden consultarse.» |

La ficha muestra el estado de autorización, la fecha de la última decisión, quién puede solicitar (supervisor del
proyecto) y quién puede autorizar (aprobadores designados del área), sin exponer información a usuarios sin acceso.
