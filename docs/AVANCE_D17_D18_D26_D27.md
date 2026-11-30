# Obligaciones contractuales D-17, D-18, D-26 y D-27

## Alcance de esta entrega

La consulta `ObligacionesContractuales::evaluar(Operacion)` identifica contratos del proyecto y contratos referenciados por compromisos, gastos o pagos de la orden. Devuelve `estado` (`correcto`, `pendiente` o `bloqueado`) y una fila por contrato con versión actual, moneda, compromisos, gasto, pago, pendiente, decisiones conformes M8 de entregables y actuaciones documentales preparadas. `correcto` solo significa que no se encontró contrato; un contrato nunca se certifica resuelto con las reglas institucionales aún pendientes. `bloqueado` indica atribución inconsistente o que los datos económicos aparentan estar liquidados sin que exista decisión contractual habilitada. `pendiente` conserva obligaciones o evidencia insuficiente.

Las decisiones M8 se consideran evidencia únicamente si la última presentación del entregable pertenece al contrato, al proyecto y a la orden, tiene decisión conforme sobre la versión y criterio vigentes, y coincide con la versión contractual actual formalizada. Una presentación posterior invalida su uso en esta consulta. Esto no demuestra por sí solo que todo el contrato se haya cumplido.

`PrepararActuacionContractual` permite a un gestor contractual designado conservar evidencia privada de la versión actual para conformidad (D-17), fundamento propuesto de liberación (D-18) o ausencia propuesta de obligaciones de la orden (D-27). Guarda identidad, ámbito, motivo, fecha, documento, huella SHA-256 y, en D-18, compromiso e importe declarado. Revalida el permiso y bloquea si hay cierre financiero confirmado. D-27 rechaza compromisos, gastos y pagos existentes de la orden y contrato. El token UUID hace idempotente el mismo contenido; otro contenido se rechaza. La fila y la auditoría se escriben en una transacción. La historia queda protegida contra UPDATE y DELETE por modelo y triggers.

Estas actuaciones son **preparatorias**. Ninguna crea conformidad contractual aprobada, extingue obligaciones, modifica compromisos, reconoce ingresos, autoriza pagos ni permite cierre financiero. La consulta no escribe ni genera notificaciones. Los documentos conservan las rutas privadas y la Policy de descarga existente.

## Contrato de integración con B-07/B-08

El consumidor puede usar la lista de contratos y los motivos para mostrar pendientes. No debe interpretar `actuaciones_preparatorias`, `decisiones_m8`, `pendiente_pago = 0` o `estado = pendiente` como autorización de liberación o cierre. Antes de permitirlos hará falta un acto decisorio independiente, con autoridad ratificada, verificación de obligaciones restantes y revalidación transaccional de versión y fotografía económica. Por esta razón no se modificaron `ConciliacionEconomica`, `GestionCierreFinanciero` ni las Actions financieras.

## Decisiones y certificación pendientes

- D-17: autoridad de conformidad contractual y requisitos documentales para contratos sin entregables.
- D-18: catálogo de actos extintivos, autoridad decisora y alcance monetario de cada acto.
- D-27: responsable de declarar y confirmar ausencia de obligaciones imputables.
- D-26/B8-5: reglas de decisión contractual para permitir conciliación y cierre; siguen bloqueadas.
- D-06: documentos mínimos por tipo de proveedor, competencia multiárea, vigencia normativa de designaciones y valor de firma.
- Certificar migración, restricciones, transacciones, concurrencia y consultas con Percona 8.4 aislado antes de producción. No se han ejecutado migraciones persistentes.
