# SIGO 1.1: avance local de D-04/D-05/D-07

Este avance se desarrolla en el worktree `feature/sigo-11-d040507`, separado del árbol de correo y selector de gastos. La referencia funcional es `docs/DECISIONES_D04_D05_D07.md` del commit documental `b323ea1`, más las precisiones posteriores de sus §3.6–§3.7 y `docs/AUDITORIA_CRUZADA_DECISIONES.md` §9 del árbol documental. Ninguna migración se ha aplicado a la base publicada.

## Implementado localmente

- D-04: designaciones nominales de gestor, aprobador y conciliador para Supervisores, con área, proceso, operación, vigencia, excepción acotada, límite opcional y registro de asignación o revocación. Administrador sin gestión económica; Auditor con lectura económica solo de sus procesos; Operador sin importes.
- D-05: registro y confirmación de gastos por personas distintas. Solicitud de pago, autorización independiente ligada a la versión y huella del borrador, invalidación al editarlo, y registro del desembolso únicamente tras autorización y comprobante. Los reenvíos del mismo token conservan una sola decisión.
- D-05 §3.6.1: los compromisos `activo` y `cumplido` conservan su importe neto en disponibilidad, indicadores, conciliación y reporte R6. Una orden con un compromiso cumplido tampoco se cancela automáticamente. El contrato no puede bajar de valor ignorando ese compromiso. La migración nueva prepara `cumplido` sin crear una transición pública. El importe original sigue inmutable y los incrementos/reducciones anteriores constan en movimientos; por eso el saldo neto se lee de `importe_vigente`, que equivale a original más incrementos autorizados menos reducciones/liberaciones. En el caso sin incrementos equivale a original menos liberado.
- D-07: la decisión `conforme` exige que el revisor declare explícitamente no conocer incidencias pendientes sin registrar. Se guarda en la recepción existente. La verificación de tickets continúa independiente y puede bloquear el cierre.

## Bloqueos deliberados

- La liberación parcial **posterior** a gastos confirmados continúa denegada hasta definir y ratificar evidencia y autorización. `cumplido` no se declara por una Action ni por la interfaz; un cambio de estado para pruebas solo se realiza en SQLite temporal.
- La conformidad contractual, corrección/devolución de pagos registrados y el procedimiento de ajuste poscierre carecen todavía de la evidencia y transición formal aprobadas. No se inventan ni se ejecutan automáticamente.
- El «No aplica» financiero requiere justificación del gestor y confirmación de un conciliador independiente (§3.6). No se infiere de un presupuesto vacío y todavía no habilita cierre.
- La relación completa de incidencias para órdenes generales y preventivas sigue sin ratificación; su requisito permanece «no verificable» y bloquea finalización.
- El cierre financiero definitivo, RF-086 y la transición final de M5 siguen bloqueados. Una solicitud de revisión no se presenta como cierre confirmado.
- La lectura económica del Administrador conserva el comportamiento anterior mientras se resuelve A-04; no se le permite escribir ni aprobar. La restricción de Auditor a procesos asignados sí se aplica a consultas agregadas.

## Certificación pendiente

Las pruebas nuevas usan SQLite temporal. La sustitución de CHECK y trigger del estado de compromisos en la migración aditiva exige certificación aislada sobre Percona 8.4 antes de cualquier despliegue. También faltan carreras reales de designación/revocación, solicitudes de pago y cumplimiento contractual. No se ha ejecutado ninguna migración en staging o producción.

La última suite completa en el worktree pasó con 1,539 pruebas y 24,238 aserciones (PHP 8.4.28). La regresión de lectura PDF conserva el barrido de documentos reales y verifica con un flujo construido que un byte CR final no trunca el contenido; el barrido ya no depende de que el compresor produzca ese byte por azar.
