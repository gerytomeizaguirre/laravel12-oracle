# Avance B-16 (indicadores) y B-18 (continuidad en estructuras inactivas)

**Rama:** `feature/sigo-11-b16-b18`, creada desde `2abfb97` (SIGO-fase6). Sin commits. Pruebas en SQLite `:memory:` con
PHP 8.4. Ninguna migración nueva.

D-11 está acordada funcionalmente y **pendiente de ratificación formal**. Esta entrega aplica solo las definiciones de
D-11 §2.2. No incorpora los puntos de §4. El D-11 de indicadores es independiente de las reglas monetarias de
D-04/D-05: los importes certificados de `IndicadoresEconomicos` y la conciliación no cambian.

## 1. B-16 — Indicadores con definición estable

### 1.1 Inventario

| Superficie | Fuente anterior | Estado tras B-16 |
|---|---|---|
| Panel operativo (`PanelOperativo`) | Conteos por estado, atrasadas, tickets abiertos/críticos | Sin cambios (conteos directos de estado) |
| Centro de mando (`CentroMando`) | Trabajo pendiente calculado en línea | Trabajo pendiente vía `IndicadoresOficiales`; nueva sección «Indicadores del período» |
| R1 Órdenes (`ReporteOperaciones`) | Total, por estado, atrasadas | + pendientes, en plazo y origen (misma fórmula) |
| R2 Tickets (`ReporteTickets`) | Total, por estado, abiertos, derivados | Sin cambios; coherente por construcción (fecha de recepción / fecha de cierre) |
| R3 Mantenimiento (`ReporteMantenimiento`) | Ocurrencias por estado | + exigibles, cumplidas a tiempo y % de cumplimiento preventivo |
| Economía (`IndicadoresEconomicos`) | Importes certificados | **Sin cambios** |
| Proyectos (`IndicadoresEntregablesProyecto`) | Conformes ÷ planificados no anulados | Sin cambios (ya coincide con D-11 «Avance de proyecto») |
| Tickets individuales (`IndicadoresTicket`) | Minutos por ticket | Sin agregados: marcas pendientes de ratificar |
| Tendencias (`TendenciasOperaciones`) | Series por período | Sin cambios |

### 1.2 Definiciones (`app/Queries/Indicadores/IndicadoresOficiales.php`)

Reglas comunes:

- Las poblaciones llegan acotadas por el llamador: `visiblePara` de la entidad más los filtros de área, proceso y período ya validados.
- Cada registro se cuenta una vez.
- Los períodos civiles (America/Tegucigalpa) se convierten a límites UTC `[desde 00:00, hasta+1 00:00)`.
- Los porcentajes se calculan con aritmética entera y redondeo half-up a dos decimales («16.67»). Valen `null` sin denominador y siempre quedan en [0, 100].
- La consulta no escribe nada.

| Indicador | Población / intervalo | Numerador | Denominador | Unidad | Incluye / excluye | Vacío |
|---|---|---|---|---|---|---|
| Trabajo pendiente | Órdenes al corte (no depende del período) | Pendientes = no terminales; vencidas = no terminales con fecha límite < hoy (Tegucigalpa); en plazo = pendientes − vencidas | — | órdenes | Finalizadas y canceladas nunca son pendientes; vencidas ⊂ pendientes | 0 |
| Origen de órdenes | Órdenes registradas (`created_at`) en el período | Una categoría por orden: preventiva > correctiva > proyecto > general (misma precedencia que R1) | — | órdenes | La suma de categorías es el total | 0 |
| Cierre técnico | Órdenes con recepción **conforme** decidida en el período | Órdenes distintas | — | órdenes | Devuelta, rechazada o anulada no cuentan; no espera al cierre financiero | 0 |
| Tiempo de cierre técnico | — | — | — | — | **No se calcula**: falta ratificar el «inicio» de la orden (D-11 §4) | `null` |
| Tickets | Registrados por `created_at` en el período; resueltos = estado Cerrado con `cerrado_at` en el período; abiertos y por verificar al corte | — | — | tickets | Una resolución propuesta no es resuelta (recibido ≠ verificado); una reapertura borra `cerrado_at` y deja de contar | 0 |
| Tiempos de tickets | — | — | — | — | **No se calculan**: marcas de primera atención y resolución verificada pendientes (D-11 §4) | — |
| Cumplimiento preventivo | Ocurrencias con fecha exigible (fecha programada) en el período | Generadas cuya orden tiene recepción conforme decidida **a más tardar el día de su fecha límite** (Tegucigalpa) | Todas menos las descartadas por cambio del plan | % | Vencidas, omitidas, bloqueadas, fallidas y órdenes canceladas permanecen en el denominador; una recepción tardía no cuenta para ningún período | `null` («Sin ocurrencias exigibles») |

**Interpretación provisional, pendiente de ratificar.** La fecha exigible es la fecha programada de la ocurrencia, el
mismo criterio que R3. «Cumplida dentro del plazo» significa recepción técnica conforme a más tardar el día de la
fecha límite de la orden generada. D-11 no define cuál de las dos fechas es la exigible.

### 1.3 Pares histórico / vigente y otras distinciones

- **Pendiente vs. vencido:** vencidas ⊂ pendientes; nunca se suman.
- **Terminado vs. cancelado:** ambos son terminales y ninguno es pendiente. La cancelada no cuenta como cumplimiento.
- **Resuelto vs. verificado:** solo cuenta el cierre tras verificación conforme.
- **Recibido vs. aprobado:** solo cuenta la recepción técnica conforme, no la solicitada.
- **Registrado vs. confirmado:** una ocurrencia sin orden o una recepción devuelta no cumplen.
- **Histórico vs. vigente:** los estados se leen al corte. Un ticket reabierto deja de estar resuelto. Una recepción decidida es inmutable (trigger B-11), por eso una conforme lo sigue siendo.

### 1.4 Seguridad

- Toda población se construye con el `visiblePara` de su entidad. Rige el mismo alcance B-01–B-04 que en listados y fichas:
  - **Operador:** solo sus tickets y su trabajo.
  - **Auditor:** solo procesos asignados vigentes.
  - **Supervisor:** su área y sus procesos.
- El Administrador ve recuentos globales y no obtiene facultades operativas.
- Un filtro de área o proceso ajeno devuelve error `filtros` en el centro de mando. En los informes se rechaza en `ResolverFiltrosReporte`, sin cambios.
- El cumplimiento preventivo solo aparece si el actor puede consultar planes (`viewAny PlanMantenimiento`).
- Pantalla, PDF y XLSX usan los mismos totales de `DefinicionReporte`: ningún formato tiene consulta propia.

## 2. B-18 — Continuidad de tickets en procesos inactivos

### 2.1 Regla aplicada (D-01 §1.2, D-07 §4.4.6)

`app/Queries/Tickets/ContinuidadTicket.php` decide si un ticket es anterior a la inactivación vigente de su proceso.
El instante de inactivación es el último evento auditado `proceso.desactivado`. Si ese evento no existe
(inactivaciones anteriores a la auditoría), el ticket se considera anterior: `RegistrarTicket` no admite procesos
inactivos.

`TicketPolicy` acepta un proceso inactivo **solo** para los actos de continuidad, y siempre revalida en el servidor
rol, permiso, asignación vigente en `proceso_usuario`, área y designación.

| Acto | Quién (sin cambios respecto al proceso activo) | Continuidad |
|---|---|---|
| Iniciar atención, seguimiento, proponer resolución | Operador responsable, del área del proceso, con acceso vigente | Permitido |
| Seguimiento de supervisión | Supervisor del área con acceso vigente (**el Administrador no**) | Permitido |
| Verificar / devolver / reabrir resolución invalidada | Supervisor del área, aprobador designado vigente, con acceso; independencia B-11 | Permitido |
| Registrar ticket nuevo | — | Rechazado (`proceso_id`) |
| Clasificar, asignar, reasignar | — | Rechazado (403): trabajo nuevo |
| Derivar a correctivo, vincular a orden o proyecto | — | Rechazado (403); vincular además exige estructura activa (integración B-13) |

Cada acto de continuidad deja, en la misma transacción, un evento `ticket.continuidad.<acto>`. El evento registra el
actor, la fecha, el proceso, el estado resultante y la versión. Es idempotente: un reintento con el mismo
`token_envio` no repite el acto ni el evento. El aviso de la ficha (`data-continuidad-inactivo`) indica qué se puede
hacer. La continuidad no reactiva el proceso ni restaura asignaciones revocadas.

### 2.2 Órdenes

Una orden abierta en un proceso que después se inactiva puede recibir recepción, conformidad y finalización (D-01 §7,
caso 3). `OperacionPolicy` no exige proceso activo, por lo que no se modificó.

La prueba cubre una orden con una incidencia pendiente:

- la conformidad de la orden no resuelve el ticket;
- la supervisora de la orden no puede verificar el ticket;
- un aprobador independiente lo cierra, y entonces el requisito de incidencias pasa a «cumplido».

### 2.3 Bloqueos circulares y rutas disponibles

| Situación | Ruta disponible | Decisión pendiente |
|---|---|---|
| Responsable revocado o inactivo en un proceso inactivo | Reactivar el proceso (con motivo y auditoría), reasignar y volver a inactivar | Si la reasignación debe ser acto de continuidad sin reactivar |
| Ticket sin clasificar o sin asignar al inactivar | Reactivar el proceso | Si clasificar/asignar un ticket anterior es «completar la atención» |
| Sin verificador elegible (aprobador revocado o no independiente) | El Administrador designa otro aprobador del área (`GestionarAprobadorArea` no exige área activa) | — |
| Proceso de un **área inactiva**: el área no tiene integrantes activos, así que ningún operador cumple `area_id` | Reactivar el área | Si las áreas inactivas admiten continuidad y con qué responsables |
| Inactivar un área o proceso con tickets abiertos | Hoy no se bloquea; queda la continuidad | Si debe bloquearse o advertirse (regla no ratificada; no se implementa) |
| Correctivo necesario para un ticket anterior | Reactivar el proceso | Si la derivación entra en la continuidad |

### 2.4 Coordinación con B-17 y archivos compartidos

- No se tocaron reservas, préstamos, recursos, `RegistrarAuditoria`, `OperacionPolicy`, `DestinatariosAviso` ni `routes/web.php`.
- Los eventos `ticket.continuidad.*` reutilizan `registrarTicket` y los campos ya permitidos (`proceso_id`, `estado`, `version`).
- Los procesos inactivos siguen sin ser destino válido de reservas nuevas: no se cambió `Proceso::seleccionablesPara`.
- Archivos compartidos con posible solape: `TicketPolicy`, las acciones de tickets, `TicketController` (una variable de vista) y `tickets/show.blade.php` (un aviso).

## 3. Pruebas

| Archivo | Casos |
|---|---|
| `tests/Feature/Indicadores/IndicadoresOficialesB16Test.php` | Porcentaje exacto y división por cero; cumplimiento preventivo con límite civil, recepción tardía o devuelta, descartes, otro período; centro de mando = R3 = PDF; Auditor con o sin asignación; otra área; filtro manipulado; origen, trabajo y cierre técnico = R1; tickets = R2 con Operador, Auditor y filtro de proceso; datos vacíos sin escrituras |
| `tests/Feature/Tickets/ContinuidadProcesoInactivoB18Test.php` | Ciclo completo con devolución y auditoría; trabajo nuevo y Administrador rechazados; separación de funciones, designación revocada y otra área; responsable revocado y ruta de reactivación; ticket posterior a la inactivación y reinactivación; idempotencia; orden con incidencia pendiente y verificación independiente |

## 4. Certificación Percona pendiente

En SQLite se validaron `min(decidida_at)` agrupado, las comparaciones de instantes UTC y los subconjuntos `whereHas`.
Falta comprobar en Percona/MySQL:

- el plan de ejecución de `cumplimientoPreventivo` (join con `recepciones_orden` y agrupación);
- el formato de `fecha_limite` devuelto por el driver;
- que `max(created_at)` de `eventos_auditoria` use el índice de entidad.
