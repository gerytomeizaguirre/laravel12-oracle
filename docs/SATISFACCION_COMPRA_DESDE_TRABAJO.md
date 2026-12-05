# Encuesta de satisfacción y compra desde el trabajo

Brechas del capítulo «Órdenes de trabajo y solicitudes» del tour de referencia. Migración nueva y aditiva:
`2028_12_15_000001_crear_encuestas_y_origenes_compra` (dos tablas nuevas; no altera tickets, mantenimientos ni
solicitudes de compra).

## 1. Encuesta de satisfacción del ticket

- Quien **registró** el ticket lo califica de 1 a 5, con comentario opcional (hasta 1000 caracteres).
- Solo cuando el ticket está **cerrado**, **una sola vez** (restricción única) y dentro de los
  `EncuestaTicket::DIAS_PARA_RESPONDER` (30) días siguientes al cierre (`TicketPolicy::calificar`).
- La encuesta guarda quién atendió (`responsable_id`) y el proceso al responder; es inmutable.
- Se muestra en la ficha del ticket a quien puede verlo. La bandeja de tickets avisa al solicitante de sus tickets
  cerrados por calificar.
- Auditoría `ticket.encuesta_respondida` con la calificación; **el comentario no se copia** a la bitácora.
- Informe M11 «Satisfacción de los solicitantes» (`satisfaccion`), con el alcance de `Ticket::visiblePara`: filas por
  encuesta, total de respuestas, promedio y porcentaje de satisfechos (calificación 4 o 5).

## 2. Solicitud de compra desde el trabajo

- La ficha del ticket y la del mantenimiento muestran «Compras para este trabajo», con las solicitudes vinculadas que
  la cuenta puede ver y, para quien puede solicitar compras, el botón «Solicitar compra o cotización».
- El formulario abre con el proceso del trabajo y una justificación propuesta. El origen se ignora si la cuenta no puede
  ver el trabajo.
- Al guardar, `GestionCompras::solicitar` vuelve a comprobar que el trabajo existe, que la cuenta puede verlo y que
  pertenece al proceso elegido. El vínculo se guarda en `origenes_solicitud_compra`, en la misma transacción.
- Luego sigue el flujo normal de Compras: aprobación, cotizaciones, orden y recepción (`docs/ADQUISICIONES_*.md`).
- La ficha de la solicitud muestra el trabajo de origen.

## 3. Fuera de esta etapa

- Encuesta enviada por correo o a solicitantes sin cuenta.
- Encuesta para órdenes de trabajo y mantenimientos.
- Cotización directa al proveedor desde la orden, sin pasar por la solicitud de compra.

## 4. Pruebas

`tests/Feature/Tickets/SatisfaccionComprasTrabajoTest.php`:

- encuesta: solo el solicitante, valor válido, una vez, plazo de 30 días, inmutable, comentario fuera de la bitácora,
  aviso en la bandeja, informe con promedio y porcentaje, alcance de otra área;
- compra: desde un ticket y desde un mantenimiento, vínculo visible en ambos lados, origen ajeno rechazado.
