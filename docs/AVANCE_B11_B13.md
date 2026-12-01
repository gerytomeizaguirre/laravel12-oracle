# SIGO 1.1 — B-11 y B-13 (independencia del revisor técnico e incidencias verificables)

Rama `feature/sigo-11-b11-b13`, creada desde `f9dd3e9` (código consolidado en `64ac203`). Integrado en `feature/sigo-11-fase6-integracion` con código en `09c5b80` (`INTEGRACION_B11_B15.md`). Las reglas siguen D-07 §4, §4.1 y §4.4.5 de la matriz (`CIERRE_FUNCIONAL_SIGO_1_1.md`, `AUDITORIA_CRUZADA_DECISIONES.md`). El D-07 de la matriz (recepción e incidencias) no es el identificador D-07 de los documentos financieros. No se inventaron procedimientos institucionales: lo no ratificado queda bloqueado o marcado como provisional.

## 1. Matriz: existente, faltante y cambios

| Aspecto | Existente en `f9dd3e9` | Faltante | Cambio aplicado |
|---|---|---|---|
| Revisor de la recepción (M5.4) | `OperacionPolicy::revisarRecepcion`: aprobador designado activo; excluye al supervisor actual, a los responsables actuales y a los participantes de la intervención. `DecidirRecepcion` solo impide al solicitante. | Participación histórica: supervisores anteriores, responsables reasignados, quien cerró tareas o registró notas/evidencias, quien preparó el trabajo. | `IndependenciaRevisor` reconstruye supervisores, ejecutores y preparadores desde la base y la auditoría. La acción rechaza dentro de la transacción. La vista y la lista de revisores elegibles aplican el mismo filtro. `OperacionPolicy` sin cambios. |
| Registro de la decisión | Estado, decisor, fecha, motivo y huella de la versión decidida. En conforme, el motivo se sustituía por la declaración. | Observaciones del revisor en conforme; constancia de la independencia comprobada. | Columnas `observaciones_decision` e `independencia` (JSON con regla, revisor, solicitante, supervisor a cargo, participantes y `huella_revisada`). |
| Inmutabilidad | Actualización condicional en la acción. | Protección de la decisión ya registrada. | El modelo (`RecepcionOrden::booted`) y el trigger `recepcion_decidida_inmutable` (más su equivalente MySQL) impiden actualizar una recepción decidida. El modelo impide además borrarla. |
| Incidencias de órdenes generales y preventivas | `IncidenciasDeOrden` devolvía siempre «no verificable». | Relación explícita ticket↔orden con tipo, historial, verificación y vistas. | Tabla `vinculos_ticket_orden` (patrón M8.5), acciones, Policy, Form Requests, rutas, vistas y evaluación `IncidenciasOrdenGeneral`. |
| Verificación del ticket | Correctivos y proyectos exigían la recepción conforme vigente de su orden. | Lo mismo para tickets asociados a una orden general o preventiva. | `VigenciaResolucionTicket` exige la recepción conforme vigente de **esa misma** orden y la independencia del verificador respecto de ella. |

## 2. B-11: reglas implementadas

- **Partes del acto.** Se identifican quien preparó, quien ejecutó y quien revisó:
  - preparadores: creadores de actividades y tareas, y solicitantes de cualquier recepción de la orden;
  - ejecutores: responsables actuales, auditados o del alcance autorizado; transiciones a ejecución o completada; cierres de tareas; notas; evidencias; participantes de la intervención y de sus revisiones;
  - supervisores: el actual, los auditados (`supervisor_id` antes y después) y los de los alcances autorizados.
- **Quién no puede decidir.** Ningún participante en esos tres grupos, ni el solicitante. Los mensajes indican la causa.
- **Designación vigente.** Se mantiene el control existente: aprobador activo del área, supervisión del área y acceso explícito al proceso. Una designación revocada deniega el acceso.
- **Excepciones de otros actos.** Las designaciones económicas D-04 (incluidas las excepcionales) no habilitan la recepción.
- **Versión concreta.** La decisión exige la huella vigente (comportamiento M5.4) y la copia en `independencia.huella_revisada`. Una corrección abre una recepción nueva; la decisión anterior no se convierte en aprobación del trabajo nuevo.
- **Sin desvíos.**
  - La acción revalida con filas bloqueadas, aunque se invoque directamente.
  - `revisor_id`, `independencia`, `observaciones_decision` y `decidida_por_id` están prohibidos en la solicitud.
  - Una recepción de otra orden devuelve 404.
  - El participante histórico se recupera de la auditoría, así que reasignar al supervisor o al responsable no habilita a nadie.
- **Administrador.** No decide por su rol.
- **Auditoría.** Se reutiliza `RegistrarAuditoria` sin cambios, junto con el registro inmutable de la recepción. No se creó un sistema de roles paralelo.

## 3. B-13: reglas implementadas

1. **Relación inequívoca.** `vinculos_ticket_orden`:
   - una asociación vigente por ticket (`ticket_activo_id` único);
   - las asociaciones retiradas se conservan con autor, fecha y motivo;
   - triggers impiden borrar filas, alterar las retiradas o modificar los campos de origen.
2. **Tipo de orden.** `tipo_orden` (general o preventiva) se calcula en servidor:
   - preventiva cuando una ocurrencia de mantenimiento apunta a la orden;
   - las órdenes correctivas y de proyecto se rechazan;
   - una fila de otro tipo deja el requisito como «no verificable».
3. **Registro de la incidencia.** Desde la orden: «Registrar incidencia de esta orden» abre el alta del ticket con el contexto precargado, solo si se puede consultar la orden. El alta conserva la idempotencia por `token_envio`.
4. **Motivo, descripción y evidencia.** Se reutilizan los del ticket M7. Rectificar o retirar la asociación exige un motivo de al menos 10 caracteres.
5. **Responsable de atención.** La asociación exige un ticket clasificado y asignado a un responsable activo y autorizado.
6. **Resolución documentada.** Se reutiliza la propuesta de resolución M7.4. Registrarla no la verifica ni cierra el ticket.
7. **Verificación independiente.** El verificador es un aprobador designado. No es supervisor, ejecutor, preparador ni solicitante de esa orden. Se exige la recepción conforme vigente de la misma orden.
8. **Historial.** Las asociaciones vigentes y retiradas quedan con su auditoría: `ticket.orden_vinculada`, `ticket.orden_rectificada` y `ticket.orden_desvinculada`, con `operacion_id` antes y después.
9. **Permisos y alcance.**
   - Asocia el Supervisor que gestiona el ticket y puede consultar la orden y crear órdenes.
   - Proceso, subárea y activo deben coincidir con los de la orden.
   - Se deniega al Administrador por rol, al Operador, al Auditor y a otras áreas.
10. **Visibilidad en ambos expedientes.**
    - En la orden, la sección `#incidencias-orden` oculta los tickets no accesibles y los cuenta.
    - En el ticket, la sección `#orden-relacionada` muestra la asociación vigente y el historial.

Otras garantías:

- **Reintentos.** Un reintento con el mismo `token_envio` no duplica la asociación ni el ticket.
- **Estado de la orden.** Cambiar el estado de la orden no resuelve el ticket. Si la orden se cancela, la verificación conforme queda pendiente.
- **Una sola relación principal por ticket.** Correctivo, proyecto u orden general o preventiva son excluyentes.
- **Evaluación.** El requisito de incidencias de una orden general o preventiva queda:
  - **Cumplido** si la consulta completa no tiene tickets asociados o todos tienen cierre vigente;
  - **Pendiente** si alguno sigue abierto;
  - **No verificable** ante una inconsistencia.
- **Sin evidencia cruzada.** Los tickets de una orden no acreditan otra.
- **Finalización.** La orden sigue bloqueada por M10.

## 4. Decisiones pendientes y bloqueos

- **D-07 sin ratificar.** La regla de independencia se registra como «provisional» en cada decisión. La inclusión de los preparadores es una interpretación conservadora pendiente de confirmar.
- **Designación técnica excepcional entre áreas (D-07 §4.4.5): no implementada.** Sin procedimiento ratificado, solo se acepta al aprobador designado del área. Esa excepción queda bloqueada.
- **Evidencia documental del revisor (archivos propios de la revisión): no implementada.** La evidencia de la revisión es el registro de independencia, la huella de la versión revisada y las observaciones. Los archivos dependen de la clasificación documental (B-12/B-15).
- **«Consulta completa sin tickets asociados = Cumplido».** Sigue el precedente M8.5. Si negocio exige una declaración expresa para órdenes generales o preventivas, se puede añadir sin migrar.
- **Asociar un ticket existente.** Solo lo hace el Supervisor gestor tras clasificar y asignar. No hay asociación automática al registrar desde la orden.
- **Certificación en el motor de producción.** La concurrencia y los triggers MySQL deben validarse en Percona/MySQL; SQLite no sustituye esa validación.

## 5. Archivos compartidos (coordinación con B-12/B-15)

Se modificaron archivos que otras rondas pueden tocar:

- `routes/web.php`: una sola línea, `require` de `routes/tickets-ordenes.php`;
- `TicketPolicy`: nuevo método `vincularOrden`;
- `TicketController`;
- `OperacionController`;
- `VigenciaResolucionTicket`;
- `IncidenciasDeOrden`;
- `DecidirVerificacionTicket`;
- `DerivarTicketCorrectivo`;
- `VincularTicketProyecto`;
- `DecidirRecepcion` y su Form Request;
- `RecepcionOrden`;
- `Ticket`;
- vistas `operaciones/show`, `operaciones/partials/recepcion`, `tickets/show` y `tickets/crear`;
- la lista de migraciones esperadas en `HistorialMovimientosReservaE22Test`.

**Sin modificar:**

- `OperacionPolicy` y `RegistrarAuditoria`;
- el catálogo documental;
- la inactivación de áreas, procesos y subáreas;
- B-06–B-09 (solo lectura);
- `aprobadores_area`.

## 6. Migración

`2028_05_01_000001_independencia_revisor_incidencias_ordenes_b11_b13.php`:

- **Diseño:** solo amplía (columnas nulas y tabla nueva). Aplicarla sobre datos existentes requiere autorización separada.
- **Reversión:** `down()` se niega si existen asociaciones o recepciones con los datos nuevos.
- **Pruebas:** se ejecutó únicamente en SQLite `:memory:`.
