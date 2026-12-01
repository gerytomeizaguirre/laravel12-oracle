# Integración controlada B-19, B-20 y B-28 (M7)

Integración en `C:\Docker_php8\SIGO-fase6` (rama `feature/sigo-11-fase6-integracion`, base `bfecdbe1cb183962579ed23cb044c501f22171aa`, commit de código `ff10d3abd65bababba00696cb80889f9053d242e`) de:

- B-19, reapertura por el solicitante (D-07 §4.2);
- B-20, cierre sin intervención (D-07 §4.4.2);
- B-28, rectificación de verificaciones de tickets sin orden (D-07 §4.4.8).

El objetivo es un historial único y coherente de ciclos. La integración no completa ninguna de las tres brechas: todas siguen **PARCIALES** (sección 13). Los documentos de cada entrega, `AVANCE_B19_B20.md` y `AVANCE_B28.md`, se conservan íntegros y siguen siendo la referencia de cada diseño. Este documento solo recoge lo que cambia o se decide al combinarlas.

## 1. Orígenes utilizados

| Origen | Rama | Estado | Validación declarada por la entrega |
|---|---|---|---|
| `C:\Docker_php8\SIGO-b19-b20` | `feature/sigo-11-b19-b20` | sin commit sobre `bfecdbe` | 1856 pruebas, 29 371 aserciones, 183 archivos |
| `C:\Docker_php8\SIGO-b28` | `feature/sigo-11-b28` | sin commit sobre `bfecdbe` | 1857 pruebas, 29 280 aserciones, 184 archivos |

El ancestro común es `bfecdbe`, el mismo HEAD del destino. Los dos orígenes no se modificaron. Se leyeron mediante copias y parches, y su estado se verificó contra el respaldo al terminar (sección 2).

## 2. Inventarios y hashes

El respaldo previo está en `C:\Docker_php8\SIGO-respaldos\integracion-b19-b20-b28-20261201-143637`.

Contenido:

- `b19-b20\` y `b28\`, cada uno con:
  - `archivos\`, la copia de los archivos cambiados;
  - `cambios-seguidos.patch` y `cambios-completos.patch` (con no seguidos);
  - `inventario.txt`, con 29 y 27 entradas respectivamente.
- `estado-git.txt`, el estado Git de los tres worktrees.
- `SHA256SUMS.txt`, 63 entradas. SHA-256 del manifiesto: `B718AA2A2A90036937EFA20C6F41F186F343F7A8C2B9E342831E114051A551F8`.

SHA-256 de los parches:

| Parche | SHA-256 |
|---|---|
| `b19-b20\cambios-completos.patch` | `7B2AD7B8198A1E607DD838F6EDC3401AA1FAA3289E3C7586D86D3EE265976850` |
| `b19-b20\cambios-seguidos.patch` | `4ECE764D6D37384BEB8804C737556F76464DB85AB07D91B5B0C21DAF6BA0EDB7` |
| `b28\cambios-completos.patch` | `2872B788762C64AFA6893E4FE5FACE91ADDAC5F0FEEA8FA7F4A022B360664A66` |
| `b28\cambios-seguidos.patch` | `51C522624BEA3388676CAAAF171FB5C7325D44468AB54FD23FE20E4DDED8AAAC` |

Verificaciones realizadas:

- **Manifiesto:** recalculado sin discrepancias.
- **Copias:** idénticas byte a byte a los originales.
- **Reproducción:** cada parche, aplicado sobre una extracción limpia de `bfecdbe`, reproduce todos los archivos de su origen.

**Ensayo previo.** El ensayo se hizo en una copia aislada de `bfecdbe` (repositorio desechable en el directorio temporal de la sesión). Allí se confirmó B-19/B-20 y se aplicó B-28 con `git apply --3way` contra el ancestro común. Los conflictos se resolvieron y las pruebas dirigidas pasaron en el ensayo antes de copiar nada al destino.

Se transfirieron 47 rutas: 19 modificadas y 28 nuevas. Tras la copia, cada archivo se comparó por SHA-256 entre el ensayo y el destino, con 0 discrepancias.

## 3. Conflictos

| Archivo | Tipo | Resolución |
|---|---|---|
| `app/Actions/Seguridad/RegistrarAuditoria.php` | textual | Unión de las listas permitidas de `ticket`. Campos: `rectificacion`, `reapertura`, `ticket_anterior_id`. Valores: `rectificacion_id`, `reapertura_id`, `ticket_anterior_id`, `sin_intervencion`, `evidencias`, `ciclo`. No se registran motivos, tokens, nombres de archivo ni contenidos de evidencias. |
| `app/Models/Ticket.php` | textual | Se conservan `rectificaciones()` (B-28), `reaperturas()`, `ticketAnterior()` y `ticketsPosteriores()` (B-19). |
| `app/Policies/TicketPolicy.php` | textual | Se conservan los cinco métodos: `solicitarReapertura`, `registrarVinculado`, `proponerCierreSinIntervencion`, `solicitarRectificacion` y `decidirRectificacion`. `gestiona()` y la regla B-22 no cambian: el Administrador sigue sin triage ni verificación. |
| `app/Http/Controllers/Tickets/TicketController.php` | textual y semántico | Unión de las acciones de solo seguimiento en la línea de tiempo (B-19/B-20 y B-28). Se añadió una guarda: la decisión de rectificación solo se ofrece si la solicitud recae sobre la verificación que sostiene el cierre vigente. |
| `resources/views/tickets/show.blade.php` | textual y semántico | El historial recorre todas las verificaciones de cada propuesta (B-28: ciclo y «Rectificada») y conserva la etiqueta «Devuelta al trámite de clasificación» de los cierres sin intervención (B-20). Se añadió un aviso para solicitudes de rectificación que perdieron efecto. Sin controles duplicados, sin `id` repetidos y cada formulario con su propia bolsa de errores: `rectificacion`, `decision_rectificacion`, `verificacion`, `reapertura_solicitante` y la de cierre sin intervención. |
| `tests/Feature/Recursos/HistorialMovimientosReservaE22Test.php` | textual | La lista incluye ambas migraciones en su orden final. |
| `app/Actions/Tickets/DecidirVerificacionTicket.php` | semántico (fusión textual limpia) | Combinado y revisado (sección 6). Se añadió `ciclo` a la auditoría de las verificaciones posteriores al primer ciclo. La colisión del índice único `(resolucion_ticket_id, ciclo)` se traduce al mismo error de concurrencia. |
| `app/Actions/Tickets/DecidirRectificacionTicket.php` | integración | Registra el ciclo en `reaperturas_ticket` (secciones 5 y 8). |
| `app/Enums/OrigenReaperturaTicket.php`, `app/Models/ReaperturaTicket.php` | integración | Nuevo origen `Rectificacion` y relación `rectificacion()`. |
| `TipoSeguimientoTicket`, `ResolucionTicket`, `VerificacionTicket`, `ContinuidadTicket`, `VigenciaResolucionTicket`, `routes/web.php`, `MigracionResolucionM74Test`, `CIERRE_FUNCIONAL_SIGO_1_1.md` | fusión limpia | Revisados: unión de casos, relaciones, actos B-18 y archivos de rutas incluidos. |

## 4. Migraciones combinadas

Ambas entregas usaban el prefijo `2028_07_01_000001`. El orden queda fijado por nombre:

1. `2028_07_01_000001_reapertura_solicitante_cierre_sin_intervencion_b19_b20.php`, que crea:
   - `resoluciones_ticket.sin_intervencion`;
   - el índice único `verificaciones_ticket_id_ticket_unique`;
   - `tickets.ticket_anterior_id`;
   - `reaperturas_ticket`.
2. `2028_07_01_000002_rectificaciones_verificacion_ticket_b28.php`, **renombrada** desde `…000001_…b28.php`. Ninguna de las dos se ejecutó sobre bases persistentes. Actualizaciones:
   - se cambiaron las referencias en `MigracionResolucionM74Test`, `RectificacionCiclosB28Test` y la lista de E22;
   - `AVANCE_B28.md` conserva el nombre original, tal como se escribió en su entrega;
   - se añadió `reaperturas_ticket.rectificacion_verificacion_ticket_id`: FK nullable a `rectificaciones_verificacion_ticket`, con índice único `reaperturas_ticket_rectificacion_unique`;
   - `down()` retira la columna antes de borrar la tabla de rectificaciones.

Compatibilidad:

- **Índice compartido.** `verificaciones_ticket_id_ticket_unique` no se duplica: B-28 lo crea solo si no existe (`Schema::hasIndex`). Su `down()` lo conserva mientras exista `reaperturas_ticket`, cuya FK compuesta lo necesita.
- **Dependencia.** B-28 depende de B-19, porque modifica `reaperturas_ticket`; el orden por nombre garantiza que B-19 se aplica antes.
- **Reversión protegida.** B-28 se niega a revertir si hay rectificaciones o más de una verificación por propuesta. B-19 se niega si hay reaperturas, cierres sin intervención o tickets vinculados.
- **Pruebas.** Se probó sobre SQLite `:memory:` limpia (todas las pruebas con `RefreshDatabase`). También con historial representativo: un ticket con cierre, reapertura B-19 y nuevo cierre. En ese caso se revierte y vuelve a aplicar B-28, que deja las verificaciones existentes en el ciclo 1, no duplica el índice y conserva la reapertura. Después se completa el circuito de rectificación (`test_migracion_b28_sobre_historial_existente_con_ciclo_b19_y_orden_determinista`).
- **Corrección técnica de la reversión B-19.** Se reprodujo el fallo de `down()` en SQLite `:memory:` cuando Laravel envolvía la reconstrucción de `tickets` en una transacción, incluso sin datos B-19 que conservar. La migración desactiva solo su transacción automática; `up()` mantiene su propia transacción en SQLite y `down()` rechaza una transacción externa antes de tocar el esquema. Fuera de ella, la reversión de B-28 seguida de B-19 conserva tickets, resoluciones, verificaciones y seguimientos ordinarios. La guarda de historial B-19 permanece intacta. `MigracionCiclosB19DownTest` prueba la reversión directa, el rechazo seguro y `migrate:rollback --step=2` en SQLite temporal. No se ejecutó ninguna migración persistente.

## 5. Modelo definitivo de ciclos

`reaperturas_ticket` es el único registro de ciclos de reapertura del ticket:

| Columna | Solicitante (B-19) | Rectificación autorizada (B-28) |
|---|---|---|
| `origen` | `solicitante` | `rectificacion` |
| `numero` | correlativo por ticket, común a ambos orígenes | igual |
| `solicitada_por_id` | quien reportó el ticket | quien solicitó la rectificación (el decisor queda en la solicitud y en la auditoría) |
| `motivo` | motivo del solicitante | motivo de la solicitud de rectificación |
| `verificacion_ticket_id` | verificación conforme que pierde vigencia | verificación rectificada |
| `cerrado_at_anterior` | cierre reabierto | cierre reabierto |
| `estado_nuevo` | `en_atencion` o `pendiente_clasificacion` | `pendiente_verificacion` |
| `seguimiento_ticket_id` | seguimiento de reapertura | seguimiento de la decisión de rectificación |
| `operacion_id` | orden no finalizada relacionada, si existe | siempre `null` (B-28 solo aplica sin orden) |
| `rectificacion_verificacion_ticket_id` | `null` | solicitud autorizada (única) |

Se completa con:

- `verificaciones_ticket.ciclo`: una decisión por ciclo y propuesta, única en `(resolucion_ticket_id, ciclo)`;
- `rectificaciones_verificacion_ticket`: solicitud, decisión, fechas y estado;
- `resoluciones_ticket.sin_intervencion`;
- `tickets.ticket_anterior_id`.

Los registros son inmutables: los modelos impiden actualizar y borrar. `SolicitarReaperturaTicket` no se reutilizó para la rectificación, porque cada origen tiene su propio caso de uso.

## 6. Comportamiento de reaperturas

B-19 se comporta como en su entrega: solicitante, plazo provisional de 7 días (168 h), orden finalizada y no finalizada, B-18 y ticket vinculado. Al integrarla con B-28:

- **Último cierre.** La reapertura cita la última verificación conforme de la última propuesta. `ResolucionTicket::verificacion()` usa `latestOfMany()`, de modo que una verificación rectificada nunca vuelve a ser la vigente: tras una rectificación, la vigente es la del ciclo siguiente.
- **Plazo.** El plazo cuenta desde el último cierre: el nuevo cierre que sigue a una rectificación abre un plazo nuevo (probado).
- **Rectificación pendiente.** Si el solicitante reabre con una rectificación pendiente, la solicitud deja de poder decidirse: el ticket ya no está cerrado o su verificación ya no es la última. Se conserva como «pendiente» en el historial, con un aviso en la vista, y se admite una nueva solicitud sobre la verificación del nuevo cierre. El tratamiento definitivo de estas solicitudes queda como decisión pendiente (sección 13).
- **Reapertura por conformidad invalidada.** `ReabrirTicketInvalidado` (tickets con orden) no registra ciclo, igual que antes de la integración.

## 7. Comportamiento de cierres sin intervención

- **Propuesta (B-20).** La hace el Supervisor del proceso desde «pendiente de clasificación», con motivo y evidencia. Es un acto de triage: se bloquea en procesos inactivos y nunca lo tiene el Administrador (B-22).
- **Verificación.** La verificación independiente no cambia. La proponente no verifica.
- **Rectificación (B-28).** Una verificación conforme de un cierre sin intervención admite rectificación, porque es un ticket sin orden. La autorización devuelve el ticket a «pendiente de verificación», sobre la misma propuesta. La nueva verificación del ciclo siguiente:
  - cierra el ticket si es conforme;
  - si es devuelta, lo devuelve al **trámite de clasificación**. Es el destino B-20, no la atención, porque el ticket nunca tuvo responsable.
- **Registro.** La nota del seguimiento, la etiqueta del historial y la auditoría conservan `sin_intervencion` y añaden `ciclo`.

## 8. Comportamiento de rectificaciones

Los cinco pasos de D-07 §4.4.8 se conservan como en `AVANCE_B28.md`. La integración añade:

- **Ciclo en `reaperturas_ticket`.** La autorización registra el ciclo `rectificacion` dentro de la misma transacción en que:
  - la solicitud pasa de pendiente a autorizada, con actualización condicionada;
  - el ticket pasa de cerrado a pendiente de verificación, con versión condicionada y `cerrado_at` anulado.
- **Sin duplicados.** Un reenvío o una decisión concurrente no duplica el ciclo. Lo impiden la versión, la transición única de la solicitud y el índice único por solicitud.
- **Revalidación.** Permisos, versión, estado, ausencia de orden e independencia se revalidan dentro de la transacción, con el ticket y la solicitud bloqueados.
- **Solicitud rechazada.** No crea ciclo; el cierre sigue vigente y el solicitante conserva la reapertura B-19.
- **Ciclo único.** Una verificación ya rectificada no se rectifica dos veces y nunca vuelve a contar como vigente. El mismo ciclo no se verifica dos veces: hay idempotencia para el reenvío idéntico, error para cualquier otra decisión y el índice único `(resolucion_ticket_id, ciclo)`.
- **Auditoría.** `ticket.rectificacion_autorizada` registra `reapertura_id`; la continuidad B-18 se registra como `rectificacion_decidida`.

## 9. Separación de funciones

| Acto | Puede | No puede |
|---|---|---|
| Proponer cierre sin intervención | Supervisor del proceso activo (supervisa el área, asignación vigente, `tickets.gestionar`) | Administrador, Auditor, Operador; procesos inactivos |
| Verificar (cualquier ciclo) | Supervisor aprobador designado del área con acceso al proceso | quien propuso la resolución o el cierre; quien la atendió; quien emitió una verificación rectificada de la misma propuesta; Administrador |
| Solicitar rectificación | Supervisor del proceso (`tickets.supervisar`, supervisa el área, asignación vigente) | Administrador, Auditor, Operador |
| Decidir rectificación | aprobador designado independiente | quien la solicitó; el verificador original; quien atendió o propuso; verificadores rectificados |
| Reabrir (B-19) | quien reportó el ticket, con acceso vigente | Supervisores, Administrador (salvo sobre sus propios reportes), Auditor, Operador ajeno |

Las reglas B-22/B-30 y la privacidad de evidencias B-23/B-24 no se modificaron. El Auditor consulta y no actúa.

## 10. Pruebas cruzadas

Archivo nuevo: `tests/Feature/Tickets/IntegracionCiclosB19B20B28Test.php`, con 10 pruebas que usan las rutas y acciones reales.

1. **Circuito B-20 real.** Proponer → la proponente no verifica → verificar → solicitar rectificación → deciden personas independientes (la proponente, el verificador original y la solicitante son rechazados) → rectificación autorizada con ciclo `rectificacion` → nueva verificación devuelta al trámite de clasificación. Comprueba la auditoría sin textos libres y la vista.
2. **Rectificación rechazada.** El cierre sigue vigente y la reapertura del solicitante crea su propio ciclo.
3. **Varios ciclos.** Reapertura y rectificación comparten una numeración cronológica. Cada propuesta conserva sus ciclos de verificación. `IndicadoresTicket` no cambia (hasta B-27).
4. **Reenvíos y concurrencia.** La decisión reenviada, la decisión concurrente con versión anterior y la verificación reenviada del ciclo 2 se rechazan o son idempotentes. Los índices únicos impiden en la base un segundo ciclo por rectificación y una segunda decisión en el mismo ciclo.
5. **Reapertura con rectificación pendiente.** La solicitud queda sin efecto, se conserva y no se ofrece. Tras un nuevo cierre tampoco puede decidirse, y se admite una nueva solicitud.
6. **Órdenes.** Con orden no finalizada: hay reapertura, no hay rectificación y la nueva verificación exige el requisito técnico. Con orden finalizada: ninguna de las dos.
7. **Plazo.** Cuenta desde el último cierre tras una rectificación. Pasado el plazo procede un ticket nuevo vinculado.
8. **Roles, acceso e IDOR en las tres vías.** Administrador, Auditor y Operador rechazados; solicitud ajena por la ruta de otro ticket (404); solicitante sin acceso vigente.
9. **Migración B-28 sobre historial existente** con un ciclo B-19, en orden determinista.
10. **Proceso inactivo.** Rectificación y reapertura de tickets anteriores como continuidad B-18; propuesta B-20 bloqueada.

Se conservan además las pruebas de las entregas: `CicloTicketB19B20Test` (15), `RectificacionB28Test` y `RectificacionCiclosB28Test`.

En el ensayo pasaron Tickets (97 pruebas, 1476 aserciones), Seguridad (21, 281) y E22 (15, 93). El archivo nuevo, ejecutado en el destino, pasó con 10 pruebas y 217 aserciones.

## 11. Validación general

La validación se hizo **por bloques secuenciales, no en una única ejecución de la suite**. Se usó una sola instancia de PHPUnit a la vez, sin aumentar `memory_limit`, sobre una copia espejo de `SIGO-fase6` con SQLite `:memory:` y sin cargar `.env`.

- **Inventario:** 186 archivos de prueba asignados a 16 bloques, cada archivo exactamente una vez (0 sin asignar, 0 duplicados).
- **JUnit:** 16 informes, uno por bloque. Totales: **1882 pruebas, 29 762 aserciones; 0 fallos, 0 errores, 0 omitidas y 0 advertencias**. Los 16 bloques terminaron con código 0.
- **Coherencia con los orígenes:** hay 186 archivos frente a 183 (B-19/B-20) y 184 (B-28). Son los archivos propios de cada entrega más `IntegracionCiclosB19B20B28Test`. Las 1882 pruebas superan las de cada origen (1856 y 1857).
- **Comprobaciones estáticas:**
  - `php -l` sin errores en los 41 archivos PHP cambiados;
  - `vendor/bin/pint --test` correcto en esos 41 archivos;
  - `git diff --check` limpio;
  - compilación Blade de `tickets/show`, `tickets/crear` y `tickets/partials/ciclo` sin errores de sintaxis;
  - sin `id` duplicados en la ficha del ticket.
- **Vite:** no se ejecutó. No cambiaron CSS ni JS, y las vistas solo usan clases ya presentes en otras plantillas.

### Validación final de consolidación

Tras corregir el `down()` de B-19 y agregar `MigracionCiclosB19DownTest`, se repitió toda la validación con PHP 8.4.28 y SQLite `:memory:`. **187 archivos** se distribuyeron una sola vez en **16 bloques secuenciales**: **1885 pruebas, 29 784 aserciones, 0 fallos, 0 errores y 0 omisiones**. Los 16 informes JUnit y el inventario se conservaron en almacenamiento temporal ignorado del worktree. No se presenta como una ejecución monolítica. La prueba dirigida de los ciclos y la reversión pasó con **36 pruebas y 569 aserciones**. `php -l` pasó en los 45 archivos PHP afectados, Pint en modo comprobación pasó y `git diff --check` no mostró problemas. Las vistas de tickets se compilaron durante las pruebas Feature. Para ello se generó un manifiesto Vite local con una configuración temporal que utiliza un directorio de entorno inexistente y no lee `.env`; no se cambió CSS ni JS versionado.

## 12. Dependencias para B-27

B-27 no se desarrolló. Quedan disponibles:

- **Primera verificación válida:** por propuesta, la de menor `ciclo` con decisión `conforme` y `rectificada() = false`; en el ticket, la primera de ellas por `id`. Las rectificadas siguen consultables.
- **Ciclos con identidad, fecha, origen y actor:** `reaperturas_ticket` (`numero`, `created_at`, `origen`, `cerrado_at_anterior`, `verificacion_ticket_id`, `rectificacion_verificacion_ticket_id`, `operacion_id`).
- **Fechas de rectificación:** `rectificaciones_verificacion_ticket` (`created_at`, `decidida_at`, estado).
- **Clasificación y continuidad:** `resoluciones_ticket.sin_intervencion`, para separar los cierres sin intervención, y `tickets.ticket_anterior_id`, para la continuidad de reportes.
- **Limitaciones que B-27 debe considerar:**
  - `cerrado_at` no basta, porque se anula al reabrir;
  - `IndicadoresTicket` sigue contando reaperturas por seguimiento y no se modificó;
  - `ReabrirTicketInvalidado` no registra ciclo.

## 13. Decisiones pendientes

Se mantiene la configuración conservadora. No se ratificó nada por cuenta propia.

- **De `AVANCE_B19_B20.md` §8:**
  - plazo de 7 días y su cómputo;
  - alcance de «invalida la conformidad»;
  - reapertura sin aprobación;
  - evidencia obligatoria;
  - procesos inactivos;
  - solicitante como verificador;
  - notificaciones (D-10);
  - indicadores oficiales.
- **De `AVANCE_B28.md` §8:**
  - definición de «Supervisor del proceso» para solicitar;
  - solicitante excluido de decidir;
  - exclusión de verificadores rectificados;
  - solicitante que emite la nueva verificación;
  - procesos inactivos (B-18 §2.3);
  - tickets con orden;
  - notificaciones.
- **Nuevas de la integración:**
  1. Tratamiento de una solicitud de rectificación pendiente cuando el solicitante reabre el ticket. Hoy queda «pendiente» sin efecto y no decidible; podría cerrarse con un estado propio, lo que requiere decisión y migración.
  2. Actor del ciclo `rectificacion`: se registra a quien solicitó (paralelo a B-19); el decisor consta en la solicitud y en la auditoría.
  3. Si `ReabrirTicketInvalidado` debe registrar también un ciclo, con un origen propio.

Estado de las brechas: **B-19 PARCIAL, B-20 PARCIAL, B-28 PARCIAL**.

## 14. Certificaciones Percona

Las pruebas usan SQLite `:memory:` y no acreditan MySQL/Percona 8.4. Además de las listas de `AVANCE_B19_B20.md` §9 y `AVANCE_B28.md` §9, quedan por certificar:

- **Orden de las migraciones** `000001` → `000002` y su reversión sobre una copia de datos reales:
  - columna nueva en `reaperturas_ticket` con FK e índice único;
  - índice compartido `verificaciones_ticket_id_ticket_unique` creado una sola vez;
  - reversión de B-19 con tickets existentes en Percona; la corrección de SQLite temporal no certifica ese motor.
- **Concurrencia de la decisión de rectificación** con una reapertura del solicitante y con la nueva verificación: `lockForUpdate` del ticket y de la solicitud.
- **Colisiones de índices únicos** en transacciones concurrentes:
  - `reaperturas_ticket (ticket_id, numero)`, cuando un ciclo B-19 y uno B-28 se registran a la vez;
  - `reaperturas_ticket_rectificacion_unique`.

## 15. Riesgos restantes

- **Solicitudes de rectificación «pendientes» sin efecto** tras una reapertura (sección 13, punto 1). Son visibles y no decidibles, pero aparecen como pendientes en consultas que filtren por estado.
- **Numeración común de ciclos.** Se calcula con `max(numero) + 1` bajo el bloqueo del ticket; en Percona depende del bloqueo real (sección 14).
- **Divergencia de nombres.** `AVANCE_B28.md` cita el nombre anterior de la migración. Se dejó intacto por instrucción; el nombre vigente consta aquí.
- **Reversión de B-19 en Percona** con historial real, pendiente de certificación (sección 4).
- **Certificación pendiente.** Las migraciones y la concurrencia real en Percona 8.4 siguen sin ejecutarse; la consolidación local no las sustituye.
