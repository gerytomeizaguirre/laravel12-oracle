# B-17 / D-12 — estado de esta ronda

Base: `2abfb9729895d9aaf6ef174b06822ca78b66edbf`. Esta entrega es **parcial y no habilita préstamos**. `docs/DECISIONES_D06_D12.md` §8 deja pendiente de ratificar el aprobador de préstamos, las designaciones excepcionales y la distribución operativa M9. No se convirtió esa propuesta en una facultad efectiva.

## Cambios implementados

- `CrearReserva` rechaza una reserva ordinaria cuando un recurso adscrito a un proceso se destina a otro proceso, incluso dentro de la misma área. Las opciones del formulario ordinario siguen esa misma regla. El cruce de área ya estaba bloqueado.
- `CambiarEstadoReserva::activar` bloquea la entrega de una reserva cruzada previa que carece de aprobación verificable. No altera ni borra la fila histórica; puede seguir consultándose y resolviéndose por las acciones permitidas del módulo.
- Se registra una **solicitud pendiente** con recurso de origen, orden de destino, solicitante, finalidad, cantidad, período y token idempotente. Se valida el alcance del Supervisor sobre la orden, las estructuras activas, el estado del recurso y la disponibilidad orientativa actual. Los datos de recurso fuera de alcance no se listan: el solicitante introduce su código. La página lista únicamente sus propias solicitudes. No hay nuevas descargas ni documentos.
- La solicitud **no crea reserva, no ocupa capacidad, no autoriza entrega y no produce notificaciones**. La disponibilidad se tendrá que revalidar dentro de la futura aprobación transaccional; dos solicitudes pendientes pueden solicitar el mismo período sin exceder capacidad porque ninguna la consume.
- La migración aditiva crea `solicitudes_prestamo_recurso`. No modifica reservas ni movimientos existentes. Solo se ejecutó mediante pruebas SQLite en memoria.

## Bloqueos para completar B-17

1. Ratificar autoridad y designaciones M9, incluida la excepción interáreas; sin esto no se habilita `aprobar` ni `rechazar`.
2. Implementar aprobación independiente, transacción con bloqueos y revalidación de capacidad, plazo, contexto y token; después crear una `Reserva` trazable a esa decisión. Certificar simultaneidad en Percona.
3. Integrar entrega y devolución de la reserva aprobada, condición conforme/dañado/incompleto, responsables, evidencia, reprogramación y aviso de atraso. No asumir que el vencimiento significa devolución física.
4. Retirar las facultades operativas heredadas del Administrador en M9 y dejar solo la asignación administrativa de custodia, tras ratificar la distribución de §3.4. Las Policies actuales aún permiten altas, reservas ordinarias y movimientos del Administrador; **no debe declararse B-17 completa ni desplegarse como D-12 ratificada**.
5. Documentar y probar el circuito de designaciones excepcionales, revocación, notificación al aprobador competente y retorno a pendiente si falta independencia.

## Evidencia y riesgos

Las pruebas nuevas comprueban solicitud válida, idempotencia, no ocupación, disponibilidad insuficiente, estructura inactiva, roles, IDOR y rechazo de entregas cruzadas sin aprobación. Las pruebas heredadas de privacidad se mantienen con un escenario histórico explícito; no conceden una autorización nueva. La compatibilidad de la nueva migración y las carreras de capacidad en Percona 8.4 continúan pendientes.
