# Avance B-19 y B-20 — Reapertura por el solicitante y cierre sin intervención (M7)

- **Rama:** `feature/sigo-11-b19-b20`. **Worktree:** `C:\Docker_php8\SIGO-b19-b20`. **Base:** `bfecdbe` (`feature/sigo-11-fase6-integracion`, con B-22/B-23/B-24/B-30 integradas en el código `6eb0e93`).
- **Estado:** desarrollo local sin commits. Migración aditiva probada solo en SQLite `:memory:`; no se ejecutó sobre bases persistentes.
- **Normas:** D-07 §4.2 (B-19), §4.4.2 (B-20), §4.4.7 y §5 (`DECISIONES_D04_D05_D07.md`, pendiente de ratificación formal).
- **Fuera de alcance:** B-28 (rectificación §4.4.8) y B-27 (primera verificación válida y ciclos). Se trabajan en paralelo en `C:\Docker_php8\SIGO-b28`, worktree que no se modificó. Esta entrega no presupone su existencia.

## 1. Criterios y diagnóstico

### 1.1 Criterios exactos

**B-19 (D-07 §4.2).**
- Quien reportó el ticket y no está conforme puede pedir la reapertura, con motivo:
  - dentro de **7 días** desde el cierre;
  - solo si la orden relacionada no está finalizada.
- Pasado el plazo, o con la orden finalizada, registra un ticket nuevo vinculado al anterior. El ticket original y la recepción de la orden quedan intactos.
- Un ticket cerrado sin orden sigue la misma regla de 7 días.
- Reabrir un ticket relevante de una orden no finalizada invalida la conformidad y bloquea la finalización.
- El plazo es un parámetro institucional configurable («propuesto», CIERRE §4).

**B-20 (D-07 §4.4.2).**
- Desde «pendiente de clasificación», el Supervisor del proceso propone el cierre con motivo y evidencia. El ticket pasa a «pendiente de verificación».
- Un verificador independiente decide:
  - **conforme:** cierra el ticket;
  - **devuelto:** el ticket vuelve al trámite.
- No se crea una orden ficticia.
- El solicitante conserva la reapertura de §4.2.
- Quien propone no verifica (§5).
- No cuenta como primera atención (§4.4.7).

**Relación con B-28 y B-27.**
- B-28 rectifica verificaciones inválidas de tickets sin orden. Requisito de §4.4.8: los ciclos conservan su identidad y fecha, y «modificar `cerrado_at` no basta».
- B-27 depende de B-19 y B-28 para reconstruir ciclos y la primera verificación no rectificada.
- B-19 aporta el registro persistente de ciclos de reapertura (`reaperturas_ticket`) que B-27 y B-28 necesitan.

### 1.2 Matriz de diagnóstico

| Requisito | Comportamiento esperado | Código existente (base) | Ausente en la base | Autorización | Dependencias | Migración | Pruebas existentes | Decisión pendiente |
|---|---|---|---|---|---|---|---|---|
| B-19 reapertura por el solicitante | El solicitante reabre con motivo dentro de 7 días si la orden no está finalizada | `ReabrirTicketInvalidado` (solo verificador, conformidad invalidada); `SeguimientoTicket` tipo Reapertura; `ContinuidadTicket::ACTOS` con `reabierto` | Acción y Policy del solicitante, plazo, relación con la orden, registro de ciclo | Nueva `TicketPolicy::solicitarReapertura`: creador, `tickets.registrar`, `view`, continuidad | B-18 (procesos inactivos) | `reaperturas_ticket` | `ResolucionM74Test` (reapertura por el verificador) | Ratificar 7 días y su cómputo (168 h continuas) |
| B-19 efecto sobre la orden | Invalidar la conformidad y bloquear la finalización | `IncidenciasDeOrden` + `VigenciaResolucionTicket::cierreVigente`: un ticket no cerrado deja pendiente la incidencia | Solo el disparador (reabrir) | — | B-13 | — | `IncidenciasOrdenesGeneralesB13Test` | Interpretación: no se altera la recepción M5.4; se bloquea la finalización |
| B-19 ticket nuevo vinculado | Ticket nuevo enlazado al anterior; el anterior intacto | `RegistrarTicket`, orígenes de `create()` | Campo de vínculo y origen `desde=ticket` | Nueva `TicketPolicy::registrarVinculado`: creador del anterior, cerrado, `create` | — | `tickets.ticket_anterior_id` | `TicketsM71Test` | — |
| B-20 propuesta | El Supervisor del proceso propone el cierre desde pendiente de clasificación, con motivo y evidencia | `ResolucionTicket`, `EvidenciaTicket`, `evidencias_resolucion_ticket` | Acción, Policy y marca de cierre sin intervención | Nueva `TicketPolicy::proponerCierreSinIntervencion` = estado + `gestiona` (B-22) | B-22 | `resoluciones_ticket.sin_intervencion` | — | Propuesta en proceso inactivo (se rechaza por ahora) |
| B-20 verificación | Verificador independiente: conforme cierra, devuelto vuelve al trámite | `DecidirVerificacionTicket`, `verificarResolucion` (aprobador del área), `impedimentoVerificacion` (excluye a quien propone) | Destino de la devolución (clasificación) | Reutilizada sin cambios | B-18, B-22 | — | `ResolucionM74Test` | — |
| B-20 indicadores | Fuera de la primera atención | `IndicadoresTicket` mide la atención por seguimientos de inicio | — (sin atención no hay inicio) | — | B-16, B-27 | — | — | Tratamiento en indicadores oficiales de B-16/B-27 |

## 2. Diseño

### 2.1 Componentes reutilizados (sin duplicar)

- **B-20 sobre las estructuras de resolución.** No hay tabla nueva para B-20. La propuesta es una fila de `resoluciones_ticket` con `sin_intervencion = true`:
  - numeración común, `token_envio` único, inmutabilidad;
  - evidencias citadas mediante `evidencias_resolucion_ticket`.
- **Verificación existente.** `DecidirVerificacionTicket` y `TicketPolicy::verificarResolucion` aplican la independencia de §5:
  - `VigenciaResolucionTicket::impedimentoVerificacion` ya excluye a quien propone;
  - la designación como aprobador del área sigue vigente.
- **Continuidad B-18.** Se usan `ContinuidadTicket` (acto `reabierto`) y la auditoría `ticket.continuidad.*`.
- **Incidencias B-13.** `IncidenciasDeOrden` bloquea la finalización mientras el ticket esté reabierto.
- **Archivos.** Se extrajo `App\Support\Tickets\ArchivoEvidenciaTicket` desde `RegistrarSeguimientoTicket`. Aplica la misma validación de MIME y extensión, nombre generado y disco privado. Así el seguimiento y la propuesta comparten el código sin duplicarlo; el seguimiento conserva su comportamiento, cubierto por `SeguimientoM72Test`.

### 2.2 Componentes nuevos

| Componente | Responsabilidad |
|---|---|
| Migración `2028_07_01_000001_reapertura_solicitante_cierre_sin_intervencion_b19_b20.php` | Ver §4 |
| `config/tickets.php` | `reapertura_solicitante.dias = 7` (valor fijo, sin `env()`; parámetro provisional) |
| `App\Enums\OrigenReaperturaTicket` | Origen del ciclo: `solicitante` (extensible por B-28) |
| `App\Models\ReaperturaTicket` | Ciclo de reapertura inmutable (`updating`/`deleting` lanzan excepción) |
| `App\Queries\Tickets\ReaperturaSolicitante` | Plazo, vencimiento, orden relacionada, estado destino e impedimentos |
| `App\Actions\Tickets\SolicitarReaperturaTicket` | Reapertura transaccional, idempotente y auditada |
| `App\Actions\Tickets\ProponerCierreSinIntervencion` | Propuesta transaccional, idempotente y auditada |
| `SolicitarReaperturaSolicitud`, `ProponerCierreSinIntervencionSolicitud` | Form Requests con bolsas de error propias y campos prohibidos |
| `CicloTicketController` + `routes/tickets-ciclo.php` | Dos rutas `POST` con `can:viewAny,Ticket` y `throttle:seguimiento` |
| `resources/views/tickets/partials/ciclo.blade.php` | Formularios, ciclos registrados y enlaces entre tickets vinculados |

### 2.3 Componentes modificados

| Archivo | Cambio |
|---|---|
| `DecidirVerificacionTicket` | Una devolución de un cierre sin intervención vuelve a `pendiente_clasificacion`, no a `en_atencion`. Añade notas específicas y `sin_intervencion: true` en la auditoría |
| `RegistrarTicket`, `RegistrarTicketSolicitud` | `ticket_anterior_id` opcional, bloqueado y autorizado con `registrarVinculado`; se audita |
| `TicketController` | Origen `create?desde=ticket&anterior=ID` (precarga el contexto del anterior); `show()` muestra los eventos nuevos en el historial de seguimiento |
| `Ticket` | Relaciones `reaperturas`, `ticketAnterior` y `ticketsPosteriores`; `ticket_anterior_id` permanente |
| `ResolucionTicket` | Cast `sin_intervencion` |
| `TicketPolicy` | Tres métodos nuevos (§3); los existentes no se modifican |
| `RegistrarAuditoria` | Listas permitidas de `ticket` ampliadas: campos `reapertura` y `ticket_anterior_id`; valores `reapertura_id`, `ticket_anterior_id`, `sin_intervencion` y `evidencias` |
| `routes/web.php` | Una línea: `require __DIR__.'/tickets-ciclo.php';` |
| `tickets/show.blade.php`, `tickets/crear.blade.php` | Inclusión del parcial; etiquetas «Cierre sin intervención», «Motivo», «Comprobación» y «Devuelta al trámite de clasificación»; vínculo con el ticket anterior |

## 3. Reglas de negocio y permisos

### 3.1 B-20: cierre sin intervención

1. **Quién propone.** `proponerCierreSinIntervencion` exige el estado `pendiente_clasificacion` y `TicketPolicy::gestiona`:
   - Supervisor con `tickets.gestionar`;
   - supervisa el área del proceso;
   - tiene asignado el proceso;
   - el proceso está activo.
   El Administrador queda fuera (B-22).
2. **Qué datos exige.** Motivo (10–5000 caracteres), comprobación realizada (10–2000) y **al menos una evidencia**: citada del mismo ticket o adjunta como JPG, PNG o PDF de hasta 10 MB. Se rechazan las evidencias de otro ticket.
3. **Derivaciones.** Se rechaza si existe orden correctiva, proyecto vigente u orden vinculada. No se crea orden, asignación ni responsable.
4. **Efecto.** En una transacción, con el ticket bloqueado y la versión comprobada:
   - el estado pasa a `pendiente_verificacion` y `version + 1`;
   - se crea un seguimiento de tipo resolución y una resolución numerada `sin_intervencion`;
   - se registra la evidencia, si se adjuntó, y el pivote de evidencias;
   - se audita `ticket.cierre_sin_intervencion_propuesto` con identificadores y número de evidencias, sin el texto del motivo.
5. **Idempotencia.**
   - El mismo `token_envio` devuelve la propuesta previa sin duplicar nada y borra el archivo recién subido.
   - Un token de otro ticket, de otra persona o de una resolución ordinaria se rechaza.
   - Ante un error, el archivo se elimina.
   - La autorización se comprueba antes de guardar el archivo y se repite con el ticket bloqueado.
6. **Verificación.** Se usa `verificarResolucion` sin cambios: Supervisor con `operaciones.autorizar`, aprobador designado y activo del área, con el proceso asignado, y distinto de quien propone.
   - **Conforme:** el ticket pasa a `cerrado` con `cerrado_at`.
   - **Devuelta:** exige motivo y vuelve a `pendiente_clasificacion`; luego sigue el trámite ordinario (clasificar y asignar) o admite una nueva propuesta numerada.
7. **Indicadores.** Sin seguimiento de inicio de atención no hay primera atención (§4.4.7). El cierre verificado sí se registra.

### 3.2 B-19: reapertura por el solicitante

1. **Quién reabre.** `solicitarReapertura` exige:
   - ticket `cerrado`;
   - `creado_por_id` igual al actor;
   - permiso `tickets.registrar`;
   - continuidad operable (B-18);
   - `view`, es decir, acceso vigente al proceso.
   Supervisores, verificadores, Auditor, otros operadores y el Administrador sobre tickets ajenos reciben 403. Es un derecho de quien reportó, no una facultad de rol: el Administrador solo reabre lo que él mismo registró y no gana triage.
2. **Plazo.** `config('tickets.reapertura_solicitante.dias')` = 7, contado como 168 horas continuas desde `cerrado_at`. El límite exacto aún admite la reapertura; un minuto después ya no.
3. **Orden relacionada.** Correctiva, la orden del proyecto vigente o una orden vinculada (B-13). La orden se bloquea en la transacción:
   - si está finalizada, no se reabre y se indica el ticket nuevo vinculado;
   - si no lo está, la reapertura deja pendiente su incidencia (`IncidenciasDeOrden`), lo que bloquea la finalización hasta una nueva verificación. La recepción M5.4 no se modifica.
4. **Estado destino.**
   - `en_atencion` si hay responsable: el trabajo continúa con él;
   - `pendiente_clasificacion` si no lo hay, como tras un cierre sin intervención.
   Con el proceso inactivo, solo procede la primera opción (continuidad B-18); la segunda se rechaza porque clasificar exige proceso activo.
5. **Requisito de verificación.** La última resolución debe tener una verificación conforme, que se cita en el ciclo.
6. **Efecto.** En la transacción:
   - `cerrado_at` pasa a null y `version + 1`;
   - se crea un seguimiento de tipo Reapertura;
   - se crea la fila `reaperturas_ticket`, numerada por ticket, con `cerrado_at_anterior`, la verificación citada, el estado nuevo, el seguimiento y la orden;
   - se audita `ticket.reapertura_solicitada`, sin el motivo;
   - se registra la continuidad si el proceso está inactivo.
   La verificación anterior queda intacta y el cierre deja de estar vigente.
7. **Sin aprobación previa.** D-07 no define un paso de aprobación para la reapertura: surte efecto inmediato (interpretación documentada).
8. **Idempotencia y concurrencia.** El mismo token devuelve el ciclo previo. Una segunda petición con la versión anterior encuentra el ticket abierto y recibe 403. Un token de otro ticket se rechaza.
9. **Ticket nuevo vinculado.** Disponible para el solicitante (`registrarVinculado`):
   - se abre desde el enlace del ticket cerrado (`desde=ticket&anterior=ID`), que precarga proceso, subárea y activo;
   - el ticket anterior no cambia (estado, `cerrado_at`, versión, `updated_at`);
   - `ticket_anterior_id` es permanente;
   - un anterior ajeno o abierto se rechaza sin revelar su contenido.
10. **Notificaciones.** No se añadieron (no hay destinatarios definidos en D-10).

### 3.3 Matriz de permisos y ámbitos

| Acción | Administrador | Supervisor del proceso | Supervisor aprobador del área | Supervisor de otra área | Operador solicitante | Otro operador | Auditor |
|---|---|---|---|---|---|---|---|
| Proponer cierre sin intervención | No (B-22) | Sí, con proceso activo | Sí, si también gestiona | No | No | No | No |
| Verificar cierre sin intervención | No | No, si no es aprobador | Sí, salvo si lo propuso | No | No | No | No |
| Pedir reapertura (B-19) | Solo sus propios reportes | No (salvo si reportó) | No (salvo si reportó) | No | Sí, en plazo y con acceso vigente | No | No (sin `tickets.registrar`) |
| Ticket nuevo vinculado | Solo sobre sus propios reportes cerrados | Ídem | Ídem | No | Sí | No | No |
| Ver ciclos y vínculos | Sí (lectura) | Sí | Sí | No | Sí | Según su acceso al proceso | Sí (lectura) |

En todas las acciones, revocar `proceso_usuario`, la supervisión del área o la designación surte efecto en la siguiente petición. Conocer el ID de otro ticket no da acceso (IDOR).

## 4. Migración nueva

`2028_07_01_000001_reapertura_solicitante_cierre_sin_intervencion_b19_b20.php` es aditiva y compatible con SQLite y MySQL/Percona:

- `resoluciones_ticket.sin_intervencion`: boolean, default `false`. Las filas existentes quedan como resoluciones técnicas.
- Único `verificaciones_ticket(id, ticket_id)`, destino de la clave compuesta.
- `tickets.ticket_anterior_id`: nullable, FK a `tickets` con `restrictOnDelete`.
- Tabla `reaperturas_ticket`:
  - claves: `ticket_id`, `numero` (único por ticket), `token_envio` (único);
  - datos: `origen`, `solicitada_por_id`, `motivo`, `verificacion_ticket_id`, `cerrado_at_anterior`, `estado_nuevo`, `seguimiento_ticket_id` (único), `operacion_id` (nullable), `created_at`;
  - FK compuestas: `(verificacion_ticket_id, ticket_id)` y `(seguimiento_ticket_id, ticket_id)`. Impiden citar verificaciones o seguimientos de otro ticket.
- `down()` se niega si existen reaperturas, vínculos o cierres sin intervención.

Se probó únicamente en SQLite `:memory:`. Su aplicación a datos existentes requiere revisión y autorización separadas.

## 5. Pruebas

**Archivo nuevo:** `tests/Feature/Tickets/CicloTicketB19B20Test.php`, 15 pruebas y 265 aserciones, en verde.

| Ámbito | Casos |
|---|---|
| B-20 positivos | Propuesta con evidencia; verificación conforme por otra persona; devolución a clasificación; nueva propuesta numerada; continuación por la vía ordinaria |
| B-20 negativos | Administrador, Auditor, operadores y Supervisor de otra área (ruta y acción); sin evidencia; evidencia ajena; versión desactualizada; estado distinto; ticket con orden; proponente que verifica; devolución sin motivo |
| B-19 positivos | Reapertura en plazo con el responsable; segundo ciclo numerado; límite exacto de 7 días; ticket nuevo vinculado; reapertura del propio reporte del Administrador |
| B-19 negativos | Plazo vencido; orden finalizada; no solicitante, Administrador sobre ticket ajeno, Auditor, otros operadores y Supervisor de otra área; vínculo ajeno o abierto; motivo corto; versión desactualizada |
| Permisos, revocaciones e IDOR | Revocación del proceso al Supervisor y al solicitante; retirada de la supervisión del área; IDs ajenos en vínculos, evidencias y tokens |
| Estados e integridad | Transiciones, `cerrado_at`, clave compuesta de verificación, `ticket_anterior_id` permanente, inmutabilidad de `ReaperturaTicket`, `down()` protegido |
| Auditoría | Actores, eventos nuevos, `sin_intervencion: true` en la verificación, motivos no copiados, `ticket_anterior_id` en `ticket.creado`, continuidad |
| Idempotencia | Reenvío con el mismo token (con archivo) en ambas acciones; tokens reutilizados en otro ticket o por otra persona |
| Conservación histórica | La verificación original queda intacta tras reabrir; recepciones de la orden sin cambios; ticket anterior sin cambios |
| Compatibilidad B-19/B-20 | Un cierre sin intervención reabierto vuelve a clasificación y sigue el flujo técnico; `IndicadoresTicket` cuenta las reaperturas y no mide primera atención |
| B-18 y B-13 | La propuesta se rechaza con el proceso inactivo y la verificación previa continúa; la reapertura con el proceso inactivo continúa con responsable y se rechaza sin él; la incidencia de la orden vuelve a pendiente |

**Pruebas afectadas.** `tests/Feature/Tickets` completo: 72 pruebas, 1110 aserciones, en verde.

**Validación general.** 16 bloques secuenciales, un solo PHPUnit a la vez, con inventario previo: 183 archivos, cada uno asignado exactamente una vez. JUnit conservado por bloque.

- **Resultado:** 1856 pruebas, 29 371 aserciones; 0 errores, 0 fallos, 0 omitidas, 0 avisos.
- **Primera pasada:** detectó un fallo en `HistorialMovimientosReservaE22Test`. Esa prueba mantiene el inventario de migraciones posteriores y no listaba la migración nueva. Se añadió la migración a la lista (§7) y se repitió la validación completa.
- **Detención por diseño:** en la pasada final, el script se detuvo antes de B03 porque había otro PHPUnit activo, ajeno a esta ronda (worktree B-28). Se reanudó desde B03 sobre el mismo espejo una vez libre.
- Esto no equivale a una ejecución monolítica.

**Estáticas.**
- `php -l` sin errores en todos los PHP cambiados.
- `vendor/bin/pint --test` sobre los archivos cambiados: superado.
- `git diff --check`: limpio.
- Compilación Blade de `show`, `crear` y `partials/ciclo`: sin errores de sintaxis.
- Vite no se ejecutó: no cambian CSS ni JS.

## 6. Dependencias y contratos para B-28 y B-27

**Lo que B-28 necesitará de esta entrega (contratos, no implementación):**

1. **Registrar los ciclos en `reaperturas_ticket`.** Toda reapertura que produzca B-28 (rectificación de una verificación inválida) debería quedar registrada ahí con un caso nuevo de `OrigenReaperturaTicket`, por ejemplo `rectificacion`. Hay que conservar la numeración por ticket, `cerrado_at_anterior`, la verificación citada y el seguimiento. Esto cumple «modificar `cerrado_at` no basta».
2. **`ReabrirTicketInvalidado` no se tocó.** Si B-28 o B-27 deciden que la reapertura por conformidad invalidada también registre un ciclo, deberán añadirlo con un origen propio (`conformidad_invalidada`).
3. **Excluir del indicador oficial.** Una verificación rectificada no debe contarse. B-28 deberá marcarla sin borrarla: las verificaciones son inmutables y la nueva clave `verificaciones_ticket(id, ticket_id)` permite referenciarla.
4. **Rectificación de cierres sin intervención.** Las propuestas están identificadas por `resoluciones_ticket.sin_intervencion`. Los cierres sin intervención mal verificados se rectifican por §4.4.8 (B-28); B-19 no lo resuelve.
5. **Autorización.** El solicitante y el verificador original no deciden la rectificación. `TicketPolicy::solicitarReapertura` es del solicitante y no debe reutilizarse para B-28.

**Lo que B-27 puede usar desde ahora:**
- Ciclos de reapertura con fecha, origen, verificación reabierta y orden.
- Resoluciones numeradas, con la marca `sin_intervencion`.
- Verificaciones inmutables.
- `ticket_anterior_id` para encadenar reportes posteriores al plazo.

La primera verificación válida requiere además las marcas de rectificación de B-28.

## 7. Archivos transversales modificados (coordinación con Codex 2)

| Archivo | Cambio | Riesgo de conflicto con B-28 |
|---|---|---|
| `app/Policies/TicketPolicy.php` | Tres métodos añadidos después de `reabrirResolucion`; nada existente se altera | Medio: B-28 probablemente añada métodos en la misma zona |
| `app/Actions/Seguridad/RegistrarAuditoria.php` | Cuatro claves en `CAMPOS['ticket']` y `VALORES['ticket']` | Medio: B-28 ampliará las mismas listas; la resolución es la unión |
| `app/Actions/Tickets/DecidirVerificacionTicket.php` | Destino y notas del caso `sin_intervencion` | Alto si B-28 modifica la decisión de verificación |
| `routes/web.php` | Una línea `require` | Bajo |
| `app/Models/Ticket.php` | Relaciones y campo permanente | Bajo o medio |
| `resources/views/tickets/show.blade.php` | Inclusión del parcial y etiquetas | Medio |
| Migración nueva (fecha `2028_07_01`) | Tablas y columnas propias | Bajo; coordinar el orden de fechas si B-28 crea migraciones |
| `tests/Feature/Recursos/HistorialMovimientosReservaE22Test.php` | La migración nueva se añade al inventario de migraciones posteriores (convención de cada entrega) | Medio: B-28 añadirá la suya en la misma lista; la resolución es la unión ordenada |
| `Rol.php`, `OperacionPolicy.php` | **Sin cambios** | — |

## 8. Decisiones institucionales pendientes

1. **Plazo de 7 días y su cómputo.** Ratificar el valor (parámetro «propuesto», CIERRE §4) y si se cuentan días civiles en `America/Tegucigalpa` o 168 horas continuas, como se implementó.
2. **Alcance de «invalida la conformidad correspondiente».** Se implementó como pérdida de vigencia del cierre del ticket, con bloqueo de la finalización. No se anula la recepción M5.4 de la orden.
3. **Reapertura sin aprobación.** Surte efecto inmediato; confirmar que no requiere aceptación del Supervisor.
4. **Evidencia obligatoria.** El cierre sin intervención exige al menos una evidencia; confirmar si una declaración sin archivo basta en algún caso.
5. **Procesos inactivos.**
   - La propuesta de cierre sin intervención se rechaza: es triage.
   - La reapertura sin responsable también se rechaza.
   - Ratificar si el Supervisor puede cerrar sin intervención los tickets previos a la inactivación (relacionado con B-18 §2.3).
6. **Solicitante como verificador.** El solicitante no está excluido de verificar un cierre sin intervención, porque D-07 §5 no lo lista. Ratificar.
7. **Notificaciones.** Avisos de reapertura y de propuesta de cierre pendientes de D-10.
8. **Indicadores oficiales.** El tratamiento de los cierres sin intervención en B-16/B-27 sigue pendiente.

## 9. Certificaciones Percona 8.4 pendientes

Las pruebas usan SQLite en memoria; no acreditan el comportamiento de MySQL/Percona. Quedan por certificar:

- El bloqueo `lockForUpdate` del ticket y de la orden relacionada bajo concurrencia real: dos reaperturas simultáneas, y una reapertura simultánea a la finalización de la orden.
- Las FK compuestas `(verificacion_ticket_id, ticket_id)` y `(seguimiento_ticket_id, ticket_id)` y el índice único nuevo en `verificaciones_ticket`.
- Las colisiones de los únicos `token_envio` y `(ticket_id, numero)` con transacciones concurrentes, y la recuperación por `UniqueConstraintViolationException`.
- La migración sobre una copia de datos reales, incluido el valor por defecto de `sin_intervencion` en tablas pobladas.
