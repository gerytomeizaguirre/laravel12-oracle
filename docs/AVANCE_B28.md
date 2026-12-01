# B-28 — Rectificación de verificaciones de tickets sin orden

Base: `bfecdbe1cb183962579ed23cb044c501f22171aa`, rama `feature/sigo-11-b28`. La definición exacta de la matriz es **«Rectificación de verificaciones de tickets sin orden»**, M7, D-07 §4.4.8. Estado anterior: **PARCIAL**; `ReabrirTicketInvalidado` solo atendía conformidades de órdenes vinculadas cuya recepción perdió vigencia.

## Diagnóstico previo y criterio de alcance

| Criterio | Antes | Implementación autónoma | Dependencia y riesgo |
| --- | --- | --- | --- |
| Solicitud motivada y acreditada | No existía | Supervisor del proceso u original verificador, con motivo y archivo privado obligatorio | B-20 aportará la identidad del proponente de cierre sin intervención |
| Decisión independiente | Solo la verificación original | Aprobador técnico vigente del proceso, distinto de solicitante, verificador original, responsable histórico y proponente de resolución | Integrar la exclusión del proponente B-20 cuando exista |
| Historial y estado | Una decisión única por propuesta | Solicitud/decisión auditadas; verificación original conservada; autorización devuelve a `pendiente_verificacion`; nueva verificación sobre la misma resolución | B-27 definirá la lectura histórica de todos los ciclos |
| Idempotencia y concurrencia | No aplicable | Token UUID de solicitud, bloqueo del ticket y de la solicitud, versión optimista y revisión del último cierre | Certificación real sobre Percona 8.4 pendiente |
| Tickets con orden | Reapertura por pérdida de vigencia | B-28 deniega rectificar tickets vinculados a correctivo, proyecto u orden general/preventiva | B-19 trata otro tipo de reapertura; ninguna orden finalizada se toca |

No se implementaron B-19, B-20 ni B-27. El circuito B-28 funciona para la resolución ordinaria de un ticket sin orden. En la integración, B-20 debe exponer el `propuesta_por_id` del cierre sin intervención para que `DecidirRectificacionTicket` rechace expresamente a esa persona. Hasta entonces, una verificación nacida de B-20 no puede entrar a este circuito porque tal flujo no existe en esta base.

## Esquema y flujo

La migración aditiva `2028_07_01_000001_rectificaciones_verificacion_ticket_b28.php` crea `rectificaciones_verificacion_ticket`, con FK compuestas al ticket y a la verificación y evidencia del mismo ticket. Conserva actor, motivo, evidencia, decisión, decisor y fechas. Retira el índice único de `verificaciones_ticket.resolucion_ticket_id` y añade un índice histórico, para conservar la verificación anterior y permitir una nueva decisión sobre la propuesta original. La migración inversa se niega si hay rectificaciones o más de una verificación por resolución. No modifica ninguna migración histórica ni datos confirmados.

La solicitud crea una evidencia en el disco privado, un seguimiento y un evento de auditoría en la misma transacción de base de datos; si falla, elimina el archivo recién cargado. El motivo y la ruta no se copian a la bitácora general. La decisión no edita la verificación original: el estado «rectificada» se deriva de una solicitud autorizada. El rechazo conserva el cierre. La autorización invalida el cierre actual y exige una nueva verificación independiente; una solicitud pendiente impide duplicar la decisión. La descarga reutiliza el controlador privado existente y exige acceso al ticket.

Política: solo Supervisores del área con asignación vigente al proceso pueden solicitar; para decidir se exige además designación técnica de aprobador. Administrador, Operador y Auditor no deciden. El solicitante, el verificador original, quien atendió o propuso la resolución tampoco deciden, aunque acumulen funciones después. La Action revalida permisos e identidades dentro de la transacción; las rutas y Form Requests lo hacen antes.

## Límites e integración

- B-19: la reapertura solicitada por el usuario dentro de siete días no usa este procedimiento ni se habilitó aquí.
- B-20: el futuro cierre sin intervención necesita registrar proponente y someterlo a la misma exclusión personal. Su integración requiere prueba cruzada de proponente, verificador y decisor de rectificación.
- B-27: `IndicadoresTicket` y tendencias siguen con su definición actual. El historial nuevo permite distinguir verificaciones rectificadas, pero **no** redefine aún la primera verificación válida ni los ciclos oficiales de indicadores. No declarar B-27 completa.
- La secuencia de migración e índices y la concurrencia entre solicitudes/decisiones requieren certificación sobre Percona 8.4 en base desechable. Las pruebas locales usan SQLite en memoria.
- La documentación de D-07 rige el criterio funcional. No se añadió una facultad genérica ni se alteraron importes, órdenes o cierres financieros.

## Pruebas

`RectificacionB28Test` comprueba solicitud, archivo privado, decisión independiente, segunda verificación, conservación del historial, rechazo, idempotencia, revocación, cuatro roles, atención histórica, ID ajeno y Action directa. `ResolucionM74Test` y `MigracionResolucionM74Test` protegen el flujo y el esquema anterior. Registrar el resultado exacto de la regresión general en el informe de entrega; la ejecución en SQLite no equivale a certificar Percona.

---

## Continuación y finalización (sesión posterior a la interrupción de Codex 2)

Las secciones anteriores son el trabajo de Codex 2. Esta parte las conserva y registra cómo continuó el trabajo.

### 1. Recuperación del trabajo de Codex 2

- **Estado encontrado.** Rama `feature/sigo-11-b28`, HEAD `bfecdbe`.
  - 15 archivos con seguimiento modificados y 10 sin seguimiento; nada en el índice ni en commits.
  - Última escritura a las 13:55:55. Dos lecturas posteriores sin cambios descartaron trabajo concurrente sobre el worktree.
  - Los procesos de Codex que seguían activos no escribieron en él.
- **Respaldo.** `C:\Docker_php8\SIGO-respaldos\b28-codex2-recuperacion-20261201-141208` contiene:
  - copia de los 25 archivos;
  - `cambios-seguidos.patch` y `cambios-completos.patch` (con los archivos nuevos);
  - `estado.txt` (rama, HEAD y estado), `inventario.txt` y `SHA256SUMS.txt` (29 entradas).
  - Verificación: 0 discrepancias de SHA-256; copias idénticas a los originales; el parche completo aplica con `git apply --check` sobre `bfecdbe` extraído aparte y reproduce los 25 archivos.
- **Pruebas que dejó Codex 2.** `tests/Feature/Tickets` completo (65 pruebas, 910 aserciones) en verde antes de cualquier cambio.

### 2. Requisito exacto y diagnóstico

Fuentes: D-07 §4.4.8 y §5, auditoría B-19–B-31 (fila B-28) y matriz CIERRE.

| Elemento | Estado verificado |
|---|---|
| Requisito exacto | Se cumplen los cinco pasos de §4.4.8:<br>(1) solicita el Supervisor del proceso o el verificador original, con motivo y evidencia;<br>(2) decide un revisor técnico autorizado distinto del verificador original, de quien atendió y de quien propuso el cierre sin intervención; nunca el Administrador ni el Auditor;<br>(3) la verificación original se conserva y queda «rectificada»;<br>(4) el ticket vuelve a pendiente de verificación sin borrar nada;<br>(5) una nueva verificación independiente decide.<br>Además: sin plazo; no sirve para tocar órdenes finalizadas; los ciclos conservan identidad y fecha |
| Código de Codex 2 | Verificado:<br>- tabla `rectificaciones_verificacion_ticket`;<br>- `SolicitarRectificacionTicket`, `DecidirRectificacionTicket`, Form Requests, controlador y rutas;<br>- `TicketPolicy::solicitarRectificacion`/`decidirRectificacion`;<br>- nueva verificación en `DecidirVerificacionTicket`;<br>- `cierreVigente` sensible a la rectificación;<br>- continuidad B-18, vista e historial |
| Código pendiente | Detectado al revisar:<br>(a) al retirar el índice único de la propuesta se perdió la garantía en base de datos de una decisión, y la prueba de esquema se relajó;<br>(b) la migración repetía el índice `verificaciones_ticket_id_ticket_unique` de B-19/B-20;<br>(c) estados como cadenas sueltas, contra la convención de enums de AGENTS.md;<br>(d) eventos duplicados y sin etiqueta en el historial;<br>(e) errores de las Actions fuera de la bolsa del formulario;<br>(f) un verificador rectificado de un ciclo anterior podía volver a verificar en un tercer ciclo;<br>(g) pruebas faltantes de transiciones, ciclos, auditoría, designaciones, proceso inactivo e inmutabilidad |
| Pruebas existentes | `RectificacionB28Test` (8), `ResolucionM74Test`, `MigracionResolucionM74Test` (modificada por Codex 2) |
| Dependencias con B-19/B-20 | Índice compartido; contrato de ciclos en `reaperturas_ticket`; exclusión de quien propone el cierre sin intervención (§4) |
| Decisiones institucionales | §8 |
| Trabajo necesario | Corregir (a)–(g) sin rehacer el circuito ni duplicar componentes |

### 3. Lo que se completó en esta sesión

1. **Una decisión por ciclo, garantizada en la base.**
   - La migración añade `verificaciones_ticket.ciclo` (default 1, de modo que las filas existentes son el ciclo 1) y el único `(resolucion_ticket_id, ciclo)`. Sigue retirando el único antiguo por propuesta.
   - `DecidirVerificacionTicket` asigna `ciclo = anterior + 1`, y la siguiente decisión solo procede si la anterior quedó rectificada.
   - `MigracionResolucionM74Test` vuelve a exigir que una segunda decisión en el mismo ciclo falle en la base. Solo acepta un ciclo nuevo y comprueba que tampoco este admite dos decisiones. Así se restaura la protección que la versión anterior había relajado.
2. **Índice compartido con B-19/B-20.**
   - `up()` crea `verificaciones_ticket_id_ticket_unique` solo si no existe (`Schema::hasIndex`).
   - `down()` no lo retira si existe `reaperturas_ticket`, cuya FK compuesta lo necesita.
   - Se comprobó en una copia temporal con la migración B-19/B-20 aplicada antes: 28 pruebas de rectificación, resolución y esquema en verde, sin modificar ningún worktree.
3. **Enum `EstadoRectificacionTicket`** (`pendiente`, `autorizada`, `rechazada`) con etiquetas.
   - Cast en el modelo; método único `VerificacionTicket::rectificada()` que reemplaza cuatro consultas repetidas.
   - `DecidirRectificacionTicket`, `SolicitarRectificacionTicket`, `VigenciaResolucionTicket`, `TicketController` y la vista quedan adaptados.
   - `RectificacionB28Test` compara ahora `estado->value`: el tipo cambió y la aserción se mantiene.
4. **Independencia entre ciclos.** `impedimentoVerificacion` excluye a quien emitió cualquier verificación rectificada de la misma propuesta, no solo la última. Afecta a la nueva verificación y a la decisión de rectificaciones posteriores (interpretación conservadora, §8).
5. **Vista e historial.**
   - Los eventos `ticket.rectificacion_*` se muestran por su seguimiento, sin duplicarse ni aparecer sin etiqueta.
   - Se añaden el estado con etiqueta, «Ciclo N» y «Rectificada».
   - Errores de versión, motivo y decisión asociados a cada formulario: el controlador dirige los errores de las Actions a las bolsas `rectificacion` y `decision_rectificacion`.
6. **Pruebas nuevas:** `tests/Feature/Tickets/RectificacionCiclosB28Test.php` (8 pruebas; §6).

### 4. Diseño final de rectificaciones y verificaciones

- **Solicitud** (`pendiente`).
  - **Quién:** Supervisor con `tickets.supervisar`, que supervisa el área, tiene asignado el proceso y cuyo ticket sigue operable (B-18). Incluye al verificador original mientras conserve esas condiciones.
  - **Requisitos:** ticket `cerrado`, sin orden, proyecto ni vínculo; la última verificación es conforme y no tiene otra solicitud pendiente o autorizada.
  - **Datos:** motivo de al menos 10 caracteres y archivo privado JPG, PNG o PDF.
  - **Efecto:** se registran un seguimiento, la evidencia y la auditoría `ticket.rectificacion_solicitada`, sin motivo ni ruta. Token UUID idempotente.
- **Decisión** (`autorizada` o `rechazada`).
  - **Quién:** aprobador designado y activo del área, con el proceso asignado (`verificarResolucion`).
  - **Excluidos:** el solicitante, el verificador original, cualquier responsable histórico, quien propuso la resolución o atiende el ticket, y quien emitió una verificación rectificada de la propuesta.
  - **Controles:** ticket bloqueado, versión comprobada y solicitud bloqueada; solo puede decidirse la última verificación.
  - **Autorizada:** el ticket pasa a `pendiente_verificacion`, `cerrado_at` se anula y `version + 1`.
  - **Rechazada:** conserva el cierre vigente.
  - Ambas quedan auditadas (`ticket.rectificacion_autorizada|rechazada`).
- **Nueva verificación.** Ciclo N+1 sobre la misma propuesta. La verificación rectificada queda inmutable y marcada.
  - Conforme cierra de nuevo.
  - Devuelta vuelve a atención con el responsable.
  - Puede rectificarse otra vez, sin límite de ciclos.
- **Historial.**
  - `rectificaciones_verificacion_ticket` es inmutable una vez decidida y no se borra.
  - `verificaciones_ticket` es inmutable y numerada por ciclo.
  - Cada paso tiene su seguimiento.

### 5. Relación con B-19/B-20 (sin integrar)

Revisión de `C:\Docker_php8\SIGO-b19-b20` en solo lectura:

| Punto | Estado |
|---|---|
| Índice `verificaciones_ticket_id_ticket_unique` creado por ambas migraciones | **Resuelto en B-28** (guardas en `up`/`down`). En la integración conviene añadir la misma guarda a la migración de B-19/B-20 por si B-28 llegara a aplicarse antes. Hoy B-19/B-20 se ordena primero por nombre (`reapertura…` < `rectificaciones…`) |
| Ambas migraciones usan el prefijo `2028_07_01_000001` | Compatible (el orden lo da el nombre); se puede renumerar al integrar si se prefiere |
| Exclusión de quien propone el cierre sin intervención (§4.4.8.2, §5) | **Cubierta por diseño:** B-20 registra a quien propone en `resoluciones_ticket.propuesta_por_id`, que `impedimentoVerificacion` ya excluye. Probado con una propuesta equivalente (`test_quien_propuso_la_resolucion_no_decide_la_rectificacion`). La prueba con el flujo real de B-20 queda **PENDIENTE DE INTEGRACIÓN** |
| Registrar el ciclo de rectificación en `reaperturas_ticket` (contrato propuesto por B-19) | **PENDIENTE DE INTEGRACIÓN.** La tabla y `OrigenReaperturaTicket` solo existen en B-19/B-20 y no se copiaron. Al integrar, `DecidirRectificacionTicket` (rama autorizada) debería crear una fila con un origen nuevo `rectificacion`: `verificacion_ticket_id` = la rectificada, `cerrado_at_anterior`, `estado_nuevo = pendiente_verificacion` y el seguimiento de la decisión. `SolicitarReaperturaTicket` no se reutiliza |
| Cierres sin intervención rectificables | Funciona sin cambios: la propuesta B-20 es una `resolucion_ticket` con verificación. Tras autorizar, la nueva verificación devuelta lleva el ticket a clasificación (lógica de B-20 en `DecidirVerificacionTicket`). **PENDIENTE DE INTEGRACIÓN** combinar las dos ediciones de esa Action |
| `DecidirVerificacionTicket` modificada por ambas entregas | Conflicto textual previsto: B-28 cambia la comprobación de la verificación previa y añade `ciclo`; B-19/B-20 cambia el destino y las notas de `sin_intervencion`. Se combinan sin solaparse en la lógica |
| B-19 exige que la última verificación sea conforme para reabrir | Compatible: con `verificacion` = `latestOfMany` se toma la del último ciclo; una verificación rectificada deja el ticket fuera de `cerrado` |

### 6. Pruebas

- `RectificacionB28Test`, de Codex 2: 8 pruebas.
- `RectificacionCiclosB28Test`, nueva: 8 pruebas.
  - **Ciclos 1→2→3:** cada verificación se conserva; los verificadores rectificados quedan excluidos; reenvío idempotente; `cierreVigente` pendiente o cumplido según el caso.
  - **Transiciones inválidas:** ticket pendiente de verificación, versión desactualizada, segunda solicitud pendiente, tokens reutilizados por otra cuenta o en otro ticket, doble decisión y versión desactualizada al decidir.
  - **Rechazo:** conserva el cierre y admite una nueva solicitud.
  - **Roles y ámbitos:** Administrador (ruta, Action directa y vista), Auditor, Operador, Supervisor de otra área y Supervisor sin el proceso.
  - **Revocaciones:** designación de aprobador y supervisión del área.
  - **Auditoría:** actores, campos y versión, sin textos libres; el historial no duplica eventos.
  - **Nueva verificación devuelta:** vuelve a atención.
  - **Exclusión de quien propuso la resolución** (contrato de B-20).
  - **Proceso inactivo:** se rectifican tickets anteriores, queda la continuidad auditada, no se reactiva el proceso y el Administrador sigue sin facultad.
  - **Inmutabilidad:** solicitud decidida, verificación original y ciclo duplicado en la base; `down()` protegido.
- `MigracionResolucionM74Test`: una decisión por ciclo garantizada en la base.
- **Resultado dirigido.** `tests/Feature/Tickets`: 73 pruebas, 1019 aserciones, en verde.
- **Comprobación con la migración de B-19/B-20 en una copia temporal:** 28 pruebas, 463 aserciones, en verde.
- **Validación general por bloques:** ver §10.

### 7. Requisitos que B-27 necesitará

- La primera verificación válida es la de menor `id`, o menor ciclo dentro de cada propuesta, con decisión conforme y `rectificada() = false`.
- Las verificaciones rectificadas siguen disponibles para auditoría.
- Ciclos con identidad y fecha:
  - `verificaciones_ticket` (ciclo, `created_at`);
  - `rectificaciones_verificacion_ticket` (`created_at`, `decidida_at`, estado);
  - `reaperturas_ticket` de B-19, una vez integrada.
- B-27 debe unir ambos registros; no basta con `cerrado_at`.
- `IndicadoresTicket` y las tendencias no se modificaron. Se espera la integración para redefinir los indicadores oficiales.

### 8. Riesgos y decisiones institucionales pendientes

1. **«Supervisor del proceso» para solicitar.** Se exige Supervisor con `tickets.supervisar` que supervisa el área y tiene asignado el proceso. Un verificador original que perdió esas condiciones no puede solicitar (lectura conservadora).
2. **Solicitante como decisor.** El solicitante está excluido de decidir, aunque §5 no lo lista expresamente. Así lo recoge el criterio de CIERRE («solicitante y verificador original no deciden»). Ratificar.
3. **Exclusiones adicionales.** Quien emitió una verificación rectificada de la misma propuesta queda excluido de verificar o decidir en ciclos posteriores. Es una ampliación conservadora de §5 que conviene ratificar.
4. **El solicitante puede emitir la nueva verificación**, porque D-07 no lo prohíbe (probado con Laura). Ratificar si debe excluirse.
5. **Procesos inactivos.** Rectificar tickets anteriores a la inactivación se trata como continuidad B-18. Confirmar en la decisión pendiente de B-18 §2.3.
6. **Tickets con orden.** Quedan fuera de B-28 por su definición («tickets sin orden»). Su conformidad sigue la vía `ReabrirTicketInvalidado`/M5.4.
7. **Notificaciones** de solicitud y decisión pendientes de D-10.
8. **Riesgo de integración** sobre `DecidirVerificacionTicket`, `TicketPolicy`, `RegistrarAuditoria`, `TicketController`, `show.blade.php`, `routes/web.php` y la lista de migraciones de `HistorialMovimientosReservaE22Test`. Las dos entregas añaden una línea o clave en cada uno; la resolución es la unión.

### 9. Certificaciones Percona 8.4 pendientes

- **Secuencia de la migración** sobre una copia de datos reales:
  - añadir `ciclo` con valor por defecto en una tabla poblada;
  - crear `(resolucion_ticket_id, ciclo)` antes de retirar el único antiguo, para que la FK de `resolucion_ticket_id` conserve un índice;
  - guardas `hasIndex`.
- **Colisión del único `(resolucion_ticket_id, ciclo)`** con dos verificaciones simultáneas tras una rectificación.
- **`lockForUpdate`** del ticket y de la solicitud con decisiones concurrentes, y con una solicitud concurrente con la nueva verificación.
- **FK compuestas** a `verificaciones_ticket(id, ticket_id)` y `evidencias_ticket(id, ticket_id)`.
- **Orden de aplicación y reversión** con la migración de B-19/B-20 en ambos sentidos.

### 10. Validación general

16 bloques secuenciales, un solo PHPUnit a la vez, con inventario previo: 184 archivos `*Test.php`, cada uno asignado exactamente una vez. JUnit conservado por bloque.

- **Resultado:** 1857 pruebas, 29 280 aserciones; 0 errores, 0 fallos, 0 omitidas, 0 avisos.
- **No es una ejecución monolítica.**
- **Comprobaciones estáticas:**
  - `php -l` en los 24 PHP cambiados;
  - Pint (`--test`) superado tras ajustar la indentación de un bloque editado;
  - `git diff --check` limpio;
  - compilación Blade de `tickets/show` sin errores.
- **Vite** no se ejecutó: no cambian CSS ni JS.
