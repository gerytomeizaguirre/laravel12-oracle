# Matriz de cierre funcional de SIGO 1.1

**Fecha de elaboración:** 2026-11-29.

**Estado:** «Matriz de cierre funcional preliminar. Decisiones acordadas funcionalmente, pendientes de ratificación
formal».

**Naturaleza:** matriz de cierre y seguimiento. No es un documento de decisiones ni autoriza implementar: cada fase
requiere autorización separada (`REQUERIMIENTOS_SIGO.md` §7). Fuente principal: `AUDITORIA_CRUZADA_DECISIONES.md`,
contrastada con `DECISIONES_D01_D02_D09.md`, `DECISIONES_D03_D08.md`, `DECISIONES_D04_D05_D07.md`,
`DECISIONES_D06_D12.md`, `DECISIONES_D10_D11.md` y `REQUERIMIENTOS_SIGO.md`.

**Actualización de la Ronda 0 (2026-12-01):**
- se integraron B-26 y B-31 en `feature/sigo-11-fase6-integracion`, sin commit;
- se revisaron las filas B-01 a B-10, B-14, B-19, B-26 y B-31 de §3.2 según los commits integrados (`1558e0a`, `af7a616`, `64ac203`, `ff10d3a`, `0a03a19`, `d283ac3`) y la auditoría funcional `C:\Docker_php8\SIGO-respaldos\auditoria-funcional-34-decisiones`;
- se añadieron B-32 y B-33;
- se registraron los 34 acuerdos funcionales en `ACUERDOS_FUNCIONALES_SIGO_1_1.md`, **acordados con el responsable y no ratificados formalmente**.

Las filas no citadas conservan el texto del 2026-11-29 o el de su avance posterior (`AVANCE_*.md`). Los estados de §3.2 usan, desde esta ronda, el vocabulario de la auditoría: IMPLEMENTADA Y PROBADA, IMPLEMENTADA CON AJUSTES PENDIENTES, PARCIAL, NO IMPLEMENTADA, PENDIENTE DE DECISIÓN INSTITUCIONAL, PENDIENTE DE CERTIFICACIÓN ETAPA C y DIFERIDA EXPRESAMENTE. «Probada» significa pruebas automatizadas en SQLite `:memory:`, no certificación en Percona 8.4.

## Estados utilizados

| Estado | Significado |
|---|---|
| Implementada | Existe en el código, según la evidencia disponible. |
| Pendiente de pruebas | Existe, pero falta comprobar su comportamiento frente a las reglas de 1.1. |
| Parcial | Solo parte del requisito está implementada. |
| Pendiente de implementación | Todavía no está desarrollada. |
| Diferida | Excluida expresamente de SIGO 1.1. |
| Validada | Superó las pruebas de aceptación correspondientes. |

Una funcionalidad no está «validada» porque se informe que terminó de programarse. Una brecha asignada a un
trabajo en curso sigue **pendiente** hasta que su entrega se evalúe con esta matriz.

## 1. Resumen ejecutivo

**Alcance.** SIGO 1.1 conserva la estructura de once módulos (M1–M11) y los cuatro roles fijos. Las doce decisiones
D-01 a D-12 tienen propuesta funcional documentada; ninguna ampliación está ratificada formalmente (D-01 y D-02
solo están confirmadas para F1.1).

**Estado funcional.** La mayor parte de M1–M10 existe en el código. Los requisitos suman 108 RF (90 P0, 16 P1 y
2 P2). Su clasificación en `REQUERIMIENTOS_SIGO.md` (B base, A ampliación, N nuevo, C condicional) describe el
**origen** de cada requisito, no su implementación ni su validación. La revisión de coherencia del 2026-11-29
contrastó individualmente los 90 P0 (§9): **73 tienen su criterio funcional implementado, 17 están parciales y
ninguno está validado**.

**Brechas.** 31 brechas técnicas (B-01 a B-31; B-30 y B-31 añadidas en la revisión de coherencia) separan el código
de las reglas acordadas. Ninguna es una contradicción documental: las decisiones son correctas y el código está
pendiente.

**Brechas tras la Ronda 0 (2026-12-01).** Hay 33: B-01 a B-31, más B-32 y B-33, nuevas y acordadas funcionalmente. El detalle por brecha está en §3.2 y en `MATRIZ_BRECHAS_ACTUALIZADA.md` de la auditoría.

| Estado | Brechas |
|---|---|
| Implementadas y probadas; pendientes solo de Etapa C y ratificación | 13: B-01, B-02, B-03, B-04, B-05, B-10, B-12, B-13, B-14, B-19, B-22, B-24 y B-26 (cierre funcional de Etapa A) |
| Implementadas con ajustes pendientes | 7: B-06, B-09, B-11, B-18, B-20, B-23, B-28 |
| Parciales | 9: B-07, B-08, B-15, B-16, B-17, B-25, B-27, B-30, B-31 |
| No implementadas | 4: B-21, B-29, B-32, B-33 |

Ninguna está certificada en Percona 8.4. Los riesgos de la tabla siguiente describen el estado del 2026-11-29; B-01, B-03 y B-13 ya se integraron.

**Riesgos principales:**

| Riesgo | Efecto | Brechas |
|---|---|---|
| Acceso global del Auditor en órdenes, actividades, proyectos, recursos y áreas | Exposición de información fuera de los procesos asignados, contraria a D-02 confirmada. | B-01 |
| Exposición económica y facultades operativas del Administrador | Consulta y gestión económica global; clasificación de tickets; bitácora con importes; gestión de órdenes, actividades y planes. | B-03, B-22, B-23, B-24, B-30 |
| Disponibilidad presupuestaria al introducir «cumplido» | El cálculo actual suma solo compromisos activos: cumplir un compromiso liberaría por error lo ejecutado. | B-07 |
| Finalización de órdenes bloqueada | El control financiero (RF-086) sigue no verificable, de modo que hoy ninguna orden puede finalizarse. Con B-13 (consolidado en `09c5b80`), las órdenes generales y preventivas evalúan sus incidencias asociadas explícitamente; las correctivas y de proyecto conservan su relación propia. | B-08, B-13 |
| Migraciones históricas M10.1–M10.5 corregidas en su archivo original | Las bases donde ya se ejecutaron necesitan una migración correctiva hacia delante, todavía no decidida. | — (decisión pendiente del usuario) |
| Trabajo local sin integrar | El árbol de trabajo contiene cambios de correo y documentación sin commit; la implementación de D-04/D-05/D-07 sigue en un worktree aislado. Los tres archivos de M10 antes sin identificar corresponden a la corrección del selector de compromisos de la rama actual y a la corrección de fecha de la prueba fallida (§9.4); no se han ejecutado. | — |

## 2. Funcionalidades existentes

Estados según la revisión estática del código. **Evidencia de pruebas disponible:** la suite automatizada completa
se ejecutó el 2026-11-28 con 1526 de 1527 pruebas satisfactorias; el fallo
(`ContratosCompromisosM102Test::test_contrato_nuevo_con_presupuesto_no_se_formaliza_sin_cobertura_activa_autorizada`)
se debe a la diferencia de fecha UTC/local entre las 18:00 y las 24:00 de Honduras y es ajeno a las reglas de
negocio. En Percona 8.4 aislado se verificaron las comparaciones exactas y los tokens de idempotencia de
M10.1–M10.5. Ninguna funcionalidad tiene todavía pruebas de aceptación de las reglas 1.1.

| Módulo | Funcionalidad que se conserva | Evidencia (código) | Estado | Pruebas pendientes |
|---|---|---|---|---|
| M1 | Cuatro roles fijos, autenticación, recuperación e invitación por correo | `Rol`, `EnviarAccesoUsuario`, `ContrasenaController` | Implementada (corrección de transporte de correo en el árbol de trabajo, sin commit) | Envío real en el servidor |
| M2 | Procesos, subáreas y accesos explícitos (F1.1) | `proceso_usuario`, `CambiarAcceso`, `CambiarEstado` | Implementada; Pendiente de pruebas (D-01 §1, D-02 §2) | Inactivación sin bloqueo circular |
| M2 | Áreas con bloqueo de inactivación | `CambiarEstadoArea` | Implementada | — |
| M3 | Tipos, aplicabilidad tipo–proceso y activos (F1.2) | `GuardarActivo`, `CambiarAplicabilidad`, `Activo::visiblePara` | Implementada | — |
| M4 | Catálogo versionado, criterios y periodicidad (F1.3) | `catalogo_actividades`, `ValidarPlantilla` | Implementada, pendiente de validación previa | — |
| Navegación | «¿Qué va a trabajar hoy?» (F1.4) | `/despacho` | Implementada, pendiente de validación previa | — |
| M5 | Órdenes, actividades y tareas; autorización técnica por aprobador designado; recepción M5.4; requisitos de cierre | `SolicitudAutorizacion`, `DecidirRecepcion`, `VerificarCierreOperacion`, `RequisitosOrden` | Implementada; Parcial frente a D-07 (B-11) | Recepción con incompatibilidades ampliadas |
| M6 | Planes, programación por tiempo, ocurrencias únicas y vencidas, intervenciones con revisiones | `ProgramarMantenimiento`, `GenerarOcurrencia`, `GuardarIntervencion` | Implementada; Parcial frente a D-08 (por uso, B-10) | Programación por uso |
| M7 | Tickets, clasificación, asignación, atención, resolución, verificación independiente, derivación única, reapertura por conformidad invalidada | `TicketPolicy`, `DerivarTicketCorrectivo`, `VigenciaResolucionTicket`, `ReabrirTicketInvalidado` | Implementada; Parcial frente a D-07 (B-18 a B-22, B-27 a B-29) | Ciclo D-07 completo |
| M7 | Primera atención (primer paso a «en atención») | `IndicadoresTicket` | Implementada; Pendiente de pruebas (D-11 §2.3, etapa 1) | Caso de primera atención |
| M8 | Proyectos, proveedores, contratos y garantías versionados, entregables y recepciones, vínculos ticket–proyecto | `GestionContratos`, `VersionContrato`, `VersionGarantia`, `EntregableProyecto` | Implementada; Parcial frente a D-06 (B-09) | Homologación y formalización independientes |
| M8 | Ejecución mixta por entregable | `ModalidadProyecto`, `AsignacionEjecutor` | Implementada; Pendiente de pruebas (D-06 §2.5) | Asignación interna o externa exclusiva; RN-12 |
| M9 | Recursos, reservas idempotentes, entregas y devoluciones, cancelación | `CrearReserva`, `CambiarEstadoReserva`, `MovimientoReserva` | Implementada; Parcial frente a D-12 (B-17) | Préstamos y concurrencia en Percona |
| M10 | Presupuestos versionados con aprobación; compromisos; gastos con comprobante; pagos sin sobrepago ni anticipos; conciliación y solicitud de cierre | `ServicioCompromisos`, `GestionGastos`, `GestionPagos`, `GestionCierreFinanciero` | Implementada; Parcial frente a D-05 (cierre RF-086 bloqueado, B-05 a B-08) | Disponibilidad con cumplido; cierre |
| M11 | Panel operativo e indicadores económicos; avisos internos | `PanelOperativo`, `IndicadoresEconomicos`, `AvisoInterno` | Parcial (definiciones estables D-11 y exportaciones pendientes) | D-11 §2.3 |
| Transversal | Archivos privados con tipo real, nombre UUID y límite de 10 MB; bitácora de auditoría | `ArchivosPrivados`, `eventos_auditoria` | Implementada | Descargas auditadas (B-15) |

## 3. Brechas técnicas obligatorias

Prioridad: **crítica** (permisos, exposición de información o importes incorrectos), **alta** (separación de
funciones o bloqueo de flujos), **media** (completitud funcional). «Codex» indica dependencia de la finalización,
evaluación e integración del trabajo en curso de D-04/D-05/D-07; mientras tanto la brecha sigue pendiente.

### 3.1 Destacadas por permisos y exposición de información

**B-01, B-22, B-23, B-24 y B-30** encabezan el orden de trabajo.

### 3.2 Matriz completa

| ID | Descripción | Módulo | Decisión | Prioridad | Dependencias | Estado técnico conocido | Acción pendiente | Pruebas de aceptación | Solución técnica |
|---|---|---|---|---|---|---|---|---|---|
| B-01 | Auditor limitado a procesos asignados | M2, M5, M8, M9 | D-02; acuerdo 3 | Crítica | — | Integrada en `feature/sigo-11-fase6-integracion` (`1558e0a`): `Operacion::procesoAlAlcance` exige al Auditor un proceso asignado; `OperacionPolicy::verDetalleEconomico` limita la lectura económica a esos procesos; las Policies y scopes de órdenes, actividades, proyectos, recursos y áreas aplican el mismo criterio | Certificar en Percona; aplicar el mismo criterio a superficies nuevas (SLA, B-32, B-33) | Pruebas de los cuatro roles e IDOR (SQLite) | **IMPLEMENTADA Y PROBADA** · Etapa C pendiente · ratificación formal pendiente (estado actualizado en la Ronda 0 (2026-12-01)) |
| B-02 | Designaciones excepcionales limitadas al acto | Transversal | D-02, D-04 (D4) | Alta | B-04, B-01 | Integrada (`1558e0a`): excepción ligada a un acto pendiente (`acto_tipo`, `acto_id`, `acto_version`), agotable, sin listados ni `proceso_usuario`; `FacultadesEconomicas::tieneParaActo` (`AJUSTES_B02_B03_B04.md` §1 y §6) | Certificar concurrencia y agotamiento en Percona (AJUSTES §5) | `DesignacionesEconomicasD04Test`, `LecturaSupervisorOrdenD9Test` | **IMPLEMENTADA Y PROBADA** · Etapa C pendiente · ratificación formal pendiente |
| B-03 | Administrador sin gestión económica | M10 | D-04, A-04; acuerdo 5 | Crítica | — | Integrada (`1558e0a`): `presupuestos.gestionar` solo para el Supervisor; el Administrador conserva `presupuestos.administrar` (catálogos) | — | Pruebas de Policies y rutas económicas | **IMPLEMENTADA Y PROBADA** · Etapa C pendiente |
| B-04 | Designaciones económicas | M1, M10 | D-04 (D1–D11) | Alta | — | Integrada (`1558e0a`): designaciones nominales de gestor, aprobador y conciliador sin límites monetarios (D3 diferido); revocación por seis causas (`RevocarDesignacionesEconomicas`); aviso D6 sin datos económicos; Form Requests; sin inicio retroactivo | Límites monetarios diferidos (D3, decisión institucional); certificar concurrencia | `DesignacionesEconomicasD04Test` | **IMPLEMENTADA Y PROBADA** · decisión institucional pendiente (límites) · Etapa C pendiente |
| B-05 | Gasto confirmado por revisor independiente | M10 | D-05 | Alta | B-04 | Integrada (`1558e0a`): `GestionGastos::participantesGasto` excluye a creador, editores y a quien adjuntó comprobantes (`AJUSTES_B05_B08.md` §1) | — | `SeparacionGastosD05Test`, `GastosM103Test` | **IMPLEMENTADA Y PROBADA** · Etapa C pendiente |
| B-06 | Pago con autorización independiente; corrección y devolución | M10 | D-05; acuerdo 4 | Alta | B-04 | Integrada (`1558e0a`, `af7a616`): solicitud y autorización independiente, anulación acreditada, pago sustituto y reintegro (`DISENO_PENDIENTES_B06_B08.md` §9.1) | D-28 (corregir un gasto con pagos) sin aprobar; D-04 (notas) opcional | `AutorizacionPagosD05Test`, `PagosM104Test`, `AutorizacionesIndependientesD08D14Test` | **IMPLEMENTADA CON AJUSTES PENDIENTES** · decisión institucional pendiente (D-28) · Etapa C pendiente |
| B-07 | Compromiso cumplido, liberación parcial y disponibilidad | M10, M11 | D-05; acuerdos 4 y 32 | Crítica | B-09 | Integrada (`1558e0a`, `af7a616`): disponibilidad neta (§3.6.1), cumplimiento con liberación del saldo no ejecutado (D-09 parcial), reducción, liberación y cancelación con autorización (D-14) | D-13 (liberación parcial con gastos confirmados) bloqueada; conformidad y liberación contractual (D-17, D-18) solo preparatorias (`AVANCE_D17_D18_D26_D27.md`) | `AutorizacionesIndependientesD08D14Test` y suites de compromisos | **PARCIAL** · decisión institucional pendiente (D-13, D-17, D-18) · Etapa C pendiente |
| B-08 | Cierre financiero por conciliador independiente | M10, M5 | D-05; acuerdos 4 y 32 | Alta | B-07 | Integrada (`1558e0a`, `64ac203`): confirmación por conciliador, devolución (D-19), reapertura vinculada (D-20/D-21), cierre de cancelación (D-24), mecanismo de ajuste poscierre (D-22); el cierre confirmado es inmutable (`DISENO_PENDIENTES_B06_B08.md` §11–§12) | Ajustes poscierre bloqueados hasta decidir D-23 (`config/decisiones_financieras.php`); D-25 solo detecta; órdenes con contrato bloqueadas (D-26, D-27, B8-5); precisar el «cierre operativo» del acuerdo 32 (C-03) | `CierreFinancieroB08Test` y suites de reapertura y cancelación | **PARCIAL** · decisión institucional pendiente (D-23, D-25, D-26, D-27, C-03) · Etapa C pendiente |
| B-09 | Homologación y formalización independientes; Administrador fuera de M8 | M8 | D-06; acuerdo 5 | Alta | B-04 | Integrada (`af7a616`): designaciones contractuales, homologación ligada a la versión del proveedor, formalización por el Responsable contractual (`AVANCE_B09_D06.md`) | Criterios institucionales: documentos mínimos por tipo, competencia multiárea, vigencia normativa de las designaciones y valor de la firma | `ContratacionIndependienteD06Test`, `ContratosM82Test` | **IMPLEMENTADA CON AJUSTES PENDIENTES** · decisión institucional pendiente · Etapa C pendiente |
| B-10 | Medidores, lecturas, programación por uso y alertas | M3, M6 | D-03, D-08 | Media | — | Integrada desde la Fase 4 (`0a03a19`): medidores, lecturas con revisión independiente (CR-1), programación por uso y alertas de condición (`FASE4_MANTENIMIENTO_USO.md` §6–§7) | Crear un ticket desde una alerta (VI-1) y mejora de interfaz (UI-1); ratificar D4-5, D4-6 y el umbral de 72 h | `MantenimientoPorUsoTest` | **IMPLEMENTADA Y PROBADA** · ratificación pendiente · Etapa C pendiente (CR-3, CR-4, VI-5 a VI-9) |
| B-11 | Revisor técnico independiente en M5.4 | M5 | D-07 | Alta | Codex | Solo se impide a quien solicitó | Excluir Supervisor responsable, ejecutores y responsables de la intervención | Cada persona incompatible rechazada | **Implementado; consolidado en `feature/sigo-11-fase6-integracion` (código `09c5b80`)** (`AVANCE_B11_B13.md`, `INTEGRACION_B11_B15.md`); regla provisional hasta ratificar D-07; excepción técnica entre áreas bloqueada |
| B-12 | Inactivación sin nuevas selecciones ni bloqueo circular | M2, M5, M6, M9 | D-01 | Media | — | Comprobación parcial (activos) | Verificar todas las altas y permitir cierres de lo existente | D-01/D-02/D-09 §7, casos 1–5 | **Implementado; consolidado en `feature/sigo-11-fase6-integracion` (código `09c5b80`)** (`AVANCE_B12_B15.md`); tickets previos a la inactivación quedan para B-18 |
| B-13 | Incidencias verificables en órdenes generales y preventivas | M5, M7 | D-07 | Alta | — | Siempre «no verificable» | Modelar una relación verificable por tipo de orden | D-07 §4.1 | **Implementado; consolidado en `feature/sigo-11-fase6-integracion` (código `09c5b80`)** (`vinculos_ticket_orden`; `AVANCE_B11_B13.md`); «sin asociaciones = cumplido» pendiente de ratificar |
| B-14 | QR opaco y autenticado | M3, M9 | D-09 | Media | B-01 | Integrada desde la Fase 5 (`d283ac3`): identificador aleatorio, invalidable, con alternativa manual (`FASE5_MEJORAS_COMPLEMENTARIAS.md` §1.1) | Ratificar la política de invalidación y regeneración (D-09 §8); prueba con escáneres y celulares reales | Pruebas de QR de la Fase 5 | **IMPLEMENTADA Y PROBADA** · ratificación pendiente · Etapa C pendiente (dispositivos, Percona) |
| B-15 | Versionado, clasificación individual, descargas auditadas, destinatarios de avisos | Transversal | D-10 | Media | B-01, B-04 | No existen; avisos sin destinatarios por designación | Clase por documento, versiones inmutables, registro de descargas | D-10 §1 | **PARCIAL; consolidado en `feature/sigo-11-fase6-integracion` (código `09c5b80`)**: clasificación y versiones de evidencias de actividad, SHA-256 y auditoría de descargas; sin clasificación general ni avisos (D-10) (`AVANCE_B12_B15.md`) |
| B-16 | Indicadores con definición estable | M11 | D-11 | Media | B-01, B-07, B-21, B-25 | Panel e indicadores parciales | Definiciones de D-11 §2.2 y exportaciones con igual alcance | D-11 §2.3 | **PARCIAL, consolidada en `feature/sigo-11-fase6-integracion` (código `d7d6fbc`)**: `IndicadoresOficiales` (trabajo pendiente, origen, cierre técnico, tickets, cumplimiento preventivo) común a centro de mando y R1/R3; sin tiempos de cierre ni de tickets (D-11 §4); lecturas/alertas e indisponibilidad dependen de B-21/B-25 (`AVANCE_B16_B18.md`) |
| B-17 | Préstamos entre procesos y áreas; Administrador sin facultades operativas en M9 | M9 | D-12 | Alta | B-04 (aprobador); la retirada del Administrador no depende | `CrearReserva` no compara procesos; `RecursoPolicy::gestiona` global para el Administrador | Aprobación independiente; retirar acciones operativas del Administrador | D-06/D-12 §7, casos 10–19 | **PARCIAL, consolidada en `feature/sigo-11-fase6-integracion` (código `d7d6fbc`)**: solicitud pendiente idempotente sin ocupar capacidad, reserva ordinaria entre procesos y entrega cruzada heredada bloqueadas; aprobación, entrega, devolución y retirada de facultades del Administrador bloqueadas por D-12 §8 (`AVANCE_B17_D12.md`, `INTEGRACION_B16_B17_B18.md`) |
| B-18 | Tickets anteriores a la inactivación completables | M7 | D-01, D-07 | Alta | — | `TicketPolicy::gestiona` y `verificarResolucion` exigen proceso activo | Permitir atención, verificación y cierre de tickets anteriores | Ticket de proceso inactivo verificable; alta nueva rechazada | **IMPLEMENTADA y consolidada en `feature/sigo-11-fase6-integracion` (código `d7d6fbc`)** para procesos inactivos: atención, seguimiento, resolución, verificación y reapertura con `ContinuidadTicket` y auditoría `ticket.continuidad.*`; clasificar/asignar/derivar/vincular siguen bloqueados; áreas inactivas y reasignación sin reactivar quedan como decisión pendiente (`AVANCE_B16_B18.md` §2.3) |
| B-19 | Reapertura por el solicitante dentro de 168 horas | M7 | D-07; acuerdo 6 | Media | — | Integrada (`ff10d3a`) con B-20 y B-28: `SolicitarReaperturaTicket`, `TicketPolicy::solicitarReapertura`, ciclos en `reaperturas_ticket`; plazo de 7 días de 24 h (`config/tickets.php`), equivalente a las 168 h acordadas; orden finalizada bloqueada y ticket nuevo vinculado | Certificar en Percona; opcionalmente expresar el plazo en horas | `CicloTicketB19B20Test`, `IntegracionCiclosB19B20B28Test` | **IMPLEMENTADA Y PROBADA** · ratificación formal pendiente · Etapa C pendiente (`AVANCE_B19_B20.md`) |
| B-20 | Cierre sin intervención con verificación independiente | M7 | D-07 | Media | — | Integrada en `feature/sigo-11-fase6-integracion` (código `ff10d3abd65bababba00696cb80889f9053d242e`): `ProponerCierreSinIntervencion`, `resoluciones_ticket.sin_intervencion`, verificación existente reutilizada; su verificación conforme admite rectificación B-28 y la nueva verificación conserva el destino de B-20 | Ratificar evidencia obligatoria y el caso de procesos inactivos; certificar en Percona | `CicloTicketB19B20Test` e `IntegracionCiclosB19B20B28Test`: flujo real propuesta → verificación → rectificación → nuevo ciclo; proponente que nunca verifica; devolución a clasificación; roles y revocaciones | **PARCIAL**: implementada e integrada en su alcance (propuesta desde pendiente de clasificación con motivo y evidencia, sin orden ficticia, verificación independiente, devolución al trámite); propuesta en proceso inactivo bloqueada pendiente de decisión; sin certificar en Percona (`AVANCE_B19_B20.md`, `INTEGRACION_B19_B20_B28.md`) |
| B-21 | SLA configurable, esperas y ciclos; textos que citan D-03 | M7, M11 | D-07, D-11 | Media | Parámetros institucionales | No existe; `ReporteTickets` y `TendenciasTickets` citan D-03 | Configuración por prioridad, esperas registradas; corregir la referencia | D-07 §4.4.4 | Definida a nivel de regla; valores pendientes |
| B-22 | Triage sin Administrador | M7 | D-07, A-03 | Crítica | — | `TicketPolicy::gestiona` incluye al Administrador | Retirar clasificación y asignación del rol | Administrador rechazado; Supervisor del proceso aceptado | **IMPLEMENTADA e integrada en `feature/sigo-11-fase6-integracion` (commit `6eb0e93`; `INTEGRACION_B22_B23_B24_B30.md`)**: `tickets.gestionar` y `tickets.supervisar` solo del Supervisor; `TicketPolicy::gestiona` exige Supervisor del área con el proceso asignado y activo; clasificar, asignar, derivar, vincular y observar rechazados al Administrador por ruta y acción; lectura conservada (`AVANCE_B22_B30.md`) |
| B-23 | Administrador sin detalle económico | M10, M11 | D-02, A-04 | Crítica | Codex (Policies económicas compartidas) | Worktree B-23/B-24: Administrador sin `presupuestos.consultar`, `verDetalleEconomico` denegado, `finanzasVisiblesPara` vacío; panel, R6 y tendencias sujetos al mismo alcance | Validar la integración con B-22/B-30 y certificar en Percona | Pruebas dirigidas de rutas, panel, PDF/XLSX y alcance de Supervisor/Auditor | **IMPLEMENTADA e integrada en `feature/sigo-11-fase6-integracion` (commit `6eb0e93`) para M10/M11**; el valor contractual M8/B-09 bajo `ContratoPolicy` queda fuera de la regla definida y requiere decisión expresa (`AVANCE_B23_B24.md`, `INTEGRACION_B22_B23_B24_B30.md`); Percona pendiente |
| B-24 | Bitácora con campos económicos ocultos al Administrador | Transversal | D-02, A-04 | Crítica | B-23 | Worktree B-23/B-24: proyección de lectura para historiales de operación y usuario; evento original intacto | Validar la integración y comprobar superficies nuevas de auditoría al incorporarlas | Administrador recibe descripción genérica sin valores; evento íntegro para autorizados | **IMPLEMENTADA e integrada en `feature/sigo-11-fase6-integracion` (commit `6eb0e93`)**: proyección en los historiales de operación y usuario; los demás historiales visibles para el Administrador (actividad, área, plan, recurso) no reciben eventos económicos; nuevas superficies de auditoría deberán aplicarla (`INTEGRACION_B22_B23_B24_B30.md`) |
| B-25 | Períodos de indisponibilidad por activo | M3, M6 | D-03, A-08 | Media | — | Integrada en `feature/sigo-11-fase6-integracion` con B-27 (sin commit): períodos reales por activo, actores, clasificación y correcciones descriptivas auditadas (`GestionarIndisponibilidad`, `PeriodoIndisponibilidad`) | Ratificar causas y evidencia retrospectiva; certificar concurrencia en Percona | `PeriodosIndisponibilidadB25Test` e `InteraccionesB27B25Test`: permisos, ámbito, unicidad, idempotencia, historia, apertura y cierre | **PARCIAL**: captura inmediata e historial implementados; inicios retrospectivos y correcciones temporales bloqueados por D-03 §2.5; B-26 vinculará intervenciones sin sumar minutos legados; sin certificar en Percona (`AVANCE_B25.md`, `INTEGRACION_B27_B25.md`) |
| B-26 | Intervenciones vinculadas al período | M6 | D-03, A-08; acuerdos 26 y 27 | Media | B-25 | Integrada en `feature/sigo-11-fase6-integracion` en la Ronda 0 (2026-12-01), sin commit (`AVANCE_B26.md`): migración aditiva `periodo_indisponibilidad_id` con FK restrictiva; `GuardarIntervencion` vincula un período del mismo activo con fila bloqueada y **superposición** temporal (sin exigir igualdad); se admiten períodos abiertos; minutos nuevos prohibidos y legados conservados sin conversión ni suma; auditoría, historial, ficha y resumen separados | Ninguna en B-26. Correcciones con evidencia y aprobación independiente, e inicios retrospectivos: B-25 | `IntervencionPeriodoB26Test`, `InteraccionesB26B31Test` | **IMPLEMENTADA Y PROBADA — CIERRE FUNCIONAL DE ETAPA A** · Etapa C pendiente (FK, bloqueos y migración sobre datos en Percona 8.4) · ratificación formal pendiente |
| B-27 | Primera verificación válida y ciclos de resolución | M7, M11 | D-07, D-11 | Media | B-19, B-28 (integradas); marca oficial pendiente (D-11 §4) | Integrada en `feature/sigo-11-fase6-integracion` con B-25 (sin commit): `CiclosTicket` reconstruye ciclos (registro, solicitante, rectificación, conformidad invalidada) y la primera verificación conforme no rectificada sin usar `cerrado_at`; `IndicadoresTicket` conserva la resolución tras reaperturas y la desplaza tras rectificaciones; tabla de ciclos en la ficha; consulta agregada preparada para M11 sin conectar | Ratificar la marca de «resolución verificada» y el tratamiento de la conformidad invalidada; incorporar a `IndicadoresOficiales` y exportaciones tras ratificar; certificar en Percona | `CiclosResolucionB27Test`: ciclos con devoluciones, rectificación aprobada/rechazada, reapertura del solicitante, cierre sin intervención, conformidad invalidada, consulta agregada = cálculo por ticket, acceso/IDOR/revocación, solo lectura sin N+1 | **PARCIAL**: componentes M7 implementados y probados en SQLite; indicadores oficiales M11 bloqueados por D-11 §4; sin certificar en Percona (`AVANCE_B27.md`, `INTEGRACION_B27_B25.md`) |
| B-28 | Rectificación de verificaciones de tickets sin orden | M7 | D-07 | Media | B-27 consume ciclos | Integrada en `feature/sigo-11-fase6-integracion` (código `ff10d3abd65bababba00696cb80889f9053d242e`): solicitud con motivo y evidencia privada, decisión independiente, verificación original conservada y marcada rectificada, nueva verificación por ciclo (`verificaciones_ticket.ciclo`); la autorización registra el ciclo en `reaperturas_ticket` (origen `rectificacion`, único por solicitud). Migración renombrada a `2028_07_01_000002` | Ratificar las exclusiones adicionales y el tratamiento de solicitudes pendientes que pierden efecto por una reapertura; certificar en Percona | `RectificacionB28Test`, `RectificacionCiclosB28Test` e `IntegracionCiclosB19B20B28Test`: ciclos con B-19, flujo real de B-20, aprobada y rechazada, reenvíos, unicidad en base, migración sobre historial | **PARCIAL**: los cinco pasos de D-07 §4.4.8 implementados, integrados con B-19/B-20 y probados en SQLite para tickets sin orden; exclusiones adicionales pendientes de ratificar; sin certificar en Percona (`AVANCE_B28.md`, `INTEGRACION_B19_B20_B28.md`) |
| B-29 | Vigencia de los límites de SLA por ticket | M7 | D-07 | Media | B-21 | No existe | Referencia de cada ticket a sus límites al crearse | Cambio de límite sin efecto retroactivo | Definida a nivel de regla |
| B-30 | Facultades operativas indebidas del Administrador en M5 y M6 | M5, M6 | D-02, D-04, A-03 | Alta (elevable a crítica si permite eludir autorizaciones o conformidades; ver §3.3) | — | Comprobado en código (§3.3) | Separar facultades administrativas de actuaciones operativas, verificando cada permiso; no retirar automáticamente la configuración legítima | El Administrador no ejecuta decisiones operativas por su rol, ni por URL directa ni mediante acciones internas | **PARCIAL, integrada en `feature/sigo-11-fase6-integracion` (commit `6eb0e93`; `INTEGRACION_B22_B23_B24_B30.md`)**: M5 (crear, editar, cambiar estado, solicitar autorización y recepción, actividades), omisión de ocurrencias M6 y movimientos M9 (reservar, entregar, devolver, cancelar, liberar, inactivar, cambiar disponibilidad) retirados al Administrador en Policy, Action y rutas; conserva lectura, historial, alta y datos descriptivos del recurso y asignación de custodia. Pendientes de decisión: definición y activación de planes M6 (§3.3), facultades M8 (proyectos dependen del alta de la orden central) y distribución D-12 §8 (`AVANCE_B22_B30.md`) |
| B-31 | Tipo de proveedor: persona individual o empresa | M8 | D-06 (§2.3, §2.4); opción B (2026-12-01) | Media | — | Integrada en la Ronda 0 (2026-12-01), sin commit (`AVANCE_B31.md`): columna D-06 reutilizada sin migración; enum `TipoProveedor` con cast y validación cerrada; tipo auditado al crear y al cambiar (versión N+1 que reinicia la homologación); visible en ficha, listado y contrato; históricos sin tipo conservados, sin edición posible ni formalización | **Opción B acordada, sin programar:** el Administrador asigna solo área y proceso a los históricos sin alcance (acto auditado); el Gestor contractual fija el tipo por el circuito versionado. Documentos mínimos por tipo (D-06 §8) | `TipoProveedorB31Test`, `InteraccionesB26B31Test` | **PARCIAL** · programación pendiente de autorización (flujo de la opción B) · decisión institucional pendiente (documentos por tipo) · Etapa C pendiente (colación y CHECK opcional) |
| B-32 | Informe anual institucional consolidado | M11, M1 | Acuerdos 2, 33 y 34 | Media | B-16, B-21, B-24, B-27 | No existe | Consulta consolidada con datos existentes de M1–M11; PDF y XLSX reales; designación expresa de consulta; emisiones inmutables con fecha de corte, parámetros, resultados y versión; sin presupuesto institucional anual ni indicadores inventados; precisar el alcance económico de la designación (C-21) | Filtros, permisos, equivalencia de filas y totales, exportación vacía, caracteres españoles, protección frente a fórmulas, reproducibilidad | **NO IMPLEMENTADA** · brecha nueva propuesta y acordada funcionalmente (Ronda 0 (2026-12-01)) · Etapa C pendiente |
| B-33 | Compartición documental entre procesos | Transversal | Acuerdo 31 | Media | B-15 | No existe | Autorización del Supervisor del proceso propietario con destinatario, propósito, alcance, vigencia y revocación; descargas auditadas | Cuatro roles, IDOR, vencimiento, revocación y auditoría | **NO IMPLEMENTADA** · brecha nueva propuesta y acordada funcionalmente (Ronda 0 (2026-12-01)) · Etapa C pendiente |

### 3.3 Detalle de B-30 (comprobado en el código el 2026-11-29)

| Módulo | Acción | Administrador por su rol | Evidencia |
|---|---|---|---|
| M5 | Crear órdenes y correctivos | Sí (global) | `OperacionPolicy::create`; `CorrectivoController` usa `create` |
| M5 | Editar, cambiar estado (incluida la cancelación) y repetir la cancelación | Sí (global) | `OperacionPolicy::update`, `cambiarEstado`, `confirmarCancelacion` → `gestiona` |
| M5 | Solicitar autorización técnica y recepción | Sí (global) | `OperacionPolicy::solicitarAutorizacion`, `solicitarRecepcion` |
| M5 | Crear, editar, reasignar, cancelar, iniciar y completar actividades; gestionar tareas; notas y evidencias | Sí (global) | `ActividadPolicy::gestiona` |
| M5 | Decidir autorización técnica, decidir recepción, registrar intervención, decidir cierre financiero | **No** | `decidirAutorizacion` y `revisarRecepcion` exigen aprobador designado; `registrarIntervencion` exige Operador; `decidirCierreFinanciero` deniega siempre |
| M5/M10 | Preparar y presentar presupuestos | Sí | Ya cubierto por B-03 |
| M6 | Crear, editar, activar y suspender planes; omitir ocurrencias | Sí (en cualquier proceso) | `PlanMantenimientoPolicy::gestionaProceso`; `OmitirOcurrencia` usa `update` |
| M6 | Registrar intervenciones | **No** | `participaEnIntervencion` exige Operador responsable |

**Prioridad:** se mantiene **alta**. Con el código actual el rol no permite decidir autorizaciones, conformidades
ni el cierre financiero, de modo que no elude esos controles; sí solicita, ejecuta y cancela trabajo operativo
contra A-03. Que alguna de estas acciones sea configuración legítima (por ejemplo, la definición de planes)
requiere decisión expresa antes de retirarla.

### 3.4 B-02, B-03 y B-04: decisiones y diferencias de la implementación en curso

**Decisiones** (acordadas funcionalmente el 2026-11-29, pendientes de ratificación formal): D1–D9 y D11 de
`DECISIONES_D04_D05_D07.md` §2.4; D10 diferida a B-09.

**Brechas técnicas pendientes.** Revisión estática del worktree `feature/sigo-11-d040507` (código sin confirmar, no
evaluado con pruebas). No se marca nada como implementado ni validado.

| Decisión | Implementación en el worktree | Diferencia pendiente |
|---|---|---|
| D1 | Tablas `designaciones_economicas` y `eventos_designacion_economica`; `aprobadores_area` sin cambios. | Ninguna. |
| D2 | `decidirPresupuesto` exige al aprobador económico; la autorización técnica sigue en `aprobadores_area`. | Inspeccionar si quien edita partidas sin crear ni presentar la versión queda excluido. |
| D3 | `limite_importe` y `moneda_id` opcionales, con CHECK o triggers. | Retirarlos de la migración sin aplicar. |
| D4 | Excepciones por proceso u operación, con vencimiento; sin vínculo a un acto. Una excepción por proceso abre los expedientes económicos de todas sus órdenes por URL. | Ligar la excepción a un acto pendiente, agotarla al decidirse y no transferirla. |
| D5 | Confirmación de gasto y autorización de pago comprueban al autor del registro; la aprobación presupuestaria comprueba solicitante, creador y presentador. | Conciliación frente a quien autorizó pagos: pendiente con B-08. |
| D6 | La solicitud queda pendiente; no se identificó un motivo visible ni un aviso al Administrador. | Añadir el motivo y el aviso sin datos económicos sensibles. |
| D7 | No se generan designaciones automáticas. | Plan de designaciones previo al despliegue. |
| D8 | `verPresupuesto` limita al Auditor a sus procesos asignados. | Ninguna. |
| D9 | `verPresupuesto` exige una designación a cualquier Supervisor. | Lectura restringida del Supervisor de `supervisor_id` (§2.4.2 de D-04/D-05/D-07). |
| D11 | Reactivar un mismo alcance reutiliza la fila y sobrescribe sus parámetros; los eventos solo guardan acción y motivo; no hay revocación automática (bloquea en cada uso y la designación vuelve a surtir efecto si se restituye el requisito). | Conservar cada designación con sus parámetros y revocar explícitamente por las seis causas. |
| Convenciones | Validación dentro de la Action, sin Form Request; `vigente_desde` admite fechas pasadas. | Form Requests; impedir inicios retroactivos. |
| Fuera del alcance | El Administrador conserva la lectura económica completa. | **B-23** (grupo 1), sin ampliar este encargo. |
| Documentación | El worktree trabaja con la versión anterior de D-04/D-05/D-07 (sin A-04 restrictiva ni §4.4.8) y no contiene la auditoría ni D-01/D-02/D-09. | Reconciliar con los documentos vigentes. |

**Criterios de aceptación:**

| Brecha | Casos |
|---|---|
| B-02 | Excepción válida solo para su acto; acto distinto de la misma orden denegado; otra orden y listados denegados (IDOR); agotamiento al decidir; no transferencia a una versión sustituta; vencimiento y revocación; cuenta inactiva o pérdida de rol sin reactivación; manipulación de `excepcional`, `area_id` u `operacion_id`; incompatibilidades de §5 aplicadas; sin filas en `proceso_usuario`. |
| B-03 | El Administrador no prepara, presenta, aprueba, confirma ni autoriza (pantalla, ruta y Action); gestiona designaciones con registro; Supervisor sin designación sin actos económicos; aprobador sin aprobar su propia preparación; aprobaciones históricas íntegras; consulta y ejecución diferenciadas; `presupuestos.administrar` conservado. |
| B-04 | Designación ordinaria válida; revocada, vencida o con inicio retroactivo denegada; proceso fuera del alcance denegado; incompatibilidades de preparación y aprobación, de registro y confirmación de gasto, y de autorización de pago y conciliación; duplicados y concurrencia (designar o revocar durante una decisión, en Percona); falta de persona independiente con motivo y aviso; reactivación sin pérdida de historial; las seis causas de revocación; lectura del Supervisor de `supervisor_id` limitada a §2.4.2. |

**Orden:** endurecer B-04 y cerrar B-03 dentro del trabajo en curso; B-02 después de integrar B-01, porque la
denegación de listados depende de los nuevos scopes por proceso. `OperacionPolicy` la modifican ambos trabajos: hay
riesgo de conflicto al integrar.

## 4. Parámetros institucionales

| Parámetro | Decisión | Quién lo define | Quién lo ratifica |
|---|---|---|---|
| Valores de SLA por prioridad | D-07 §4.4.4 | Institución | Asesor |
| Límites monetarios por designación (diferidos por D3) | D-04 §2.1, §2.4 | Institución (montos reales, no de maqueta) | Asesor |
| Evidencias para cumplido, liberación, corrección y devolución; compromisos sin contrato | D-05 §7 | Institución | Asesor |
| Mecanismo de reapertura financiera y ajuste poscierre | D-05 §3.7 | Diseño técnico propuesto por el equipo | Asesor |
| Documentos externos mínimos por tipo de proveedor | D-06 §8 | Institución | Asesor |
| Causas de indisponibilidad y evidencias de inicios retrospectivos | D-03 §2.5 | Institución | Asesor |
| Catálogo inicial de unidades e inclusión de la vibración | D-03 §2.2 | Institución (confiabilidad de la medición) | Asesor |
| Umbral de revisión de lecturas atrasadas (72 h propuesto) | D-03 §2.4 | Institución | Asesor |
| Plazo de reapertura de tickets (7 días propuesto) | D-07 §4.2 | Institución | Asesor |
| Plazos de retención documental | D-10 §1.1 | Institución (normativa) | Asesor |
| Clasificación de evidencias operativas sensibles | D-10 §1.2 | Institución | Asesor |
| Información estructural mínima de áreas para el Auditor | D-02 §2.2 | Institución | Asesor |
| Evidencias y validador de la regularización de órdenes sin proceso | D-02 §3 | Institución | Asesor |
| Política de invalidación y regeneración de QR | D-09 §4.1 | Institución | Asesor |
| «Inicio» de una orden para el tiempo de cierre técnico | D-11 §4 | Equipo, con criterio institucional | Asesor |
| Modificación de D-01 sobre planes | D-01 §1.3 | — | Asesor (nueva ratificación) |

## 5. Funcionalidades diferidas

| Capacidad | Justificación | Referencia |
|---|---|---|
| Cuadrillas | Sin RF propio; las actividades ya se asignan a distintos responsables. | D-06/D-12 §3.2 |
| Kits | Sin requisito P0; añade complejidad a M9. | D-06/D-12 §3.2 |
| Consumibles y consumo sin devolución | RF-078 es P1 y condicional. | D-06/D-12 §3.2 |
| Operación sin conexión | RF-106 es P2 condicional; requiere sincronización, conflictos y protección local. | D-09 §4.1 |
| Disponibilidad porcentual, MTBF y OEE | Requieren datos completos y validados. | D-03 §2.5, D-11 §2.1 |
| Mantenimiento predictivo o por umbral automático | Las alertas de condición no generan trabajo automático en 1.1. | D-03/D-08 §3.3 |
| Supervisión económica global | No se crea esa facultad; requeriría una designación expresa. | D-02 §2.4 |
| Cuentas de acceso y portal de proveedores | Los proveedores no tienen cuentas en 1.1. | D-06 §2.4 |
| Derivaciones múltiples de un ticket | Una derivación principal por ticket. | D-07 §4.4.3 |
| Varias órdenes principales por proyecto | Una orden principal por proyecto. | D-06 §2.3 |
| Catálogos administrables de M9 y responsable individual de custodia | Enums fijos y custodia por área. | D-06/D-12 §3.5 |
| Reservas por Operadores | Solo Supervisores autorizados. | D-06/D-12 §3.5 |
| Anticipos y desglose fiscal | Anticipos deshabilitados; importes con impuestos incluidos. | D-05 §3.6 |
| Datos bancarios de proveedores | Fuera de la decisión sobre cuentas de acceso. | D-06 §2.4 |
| Presupuesto institucional anual global | Siguen los presupuestos por orden, mantenimiento y proyecto. | Acuerdo funcional 1 (`ACUERDOS_FUNCIONALES_SIGO_1_1.md`) |

## 6. Orden de implementación propuesto

**Propuesta de ejecución, no una orden de modificar el código.** Cada grupo requiere autorización separada.

> **Nota (2026-12-01):** el orden vigente para cerrar la Etapa A es el de las Rondas 0 a 6 de `PLAN_CIERRE_ETAPA_A.md` (auditoría funcional), que incluye B-32 y B-33. La tabla siguiente se conserva como antecedente.

| Orden | Grupo | Brechas | Dependencias |
|---|---|---|---|
| 1 | **Seguridad y alcance** — D-02 / A-04 | **B-01, B-22, B-23, B-24, B-30**; retirada del Administrador en B-17 | B-23 comparte Policies económicas con el trabajo en curso: coordinar con su integración |
| 2 | **Designaciones y separación de funciones** — D-04 | B-04, B-03, B-02 | Evaluar e integrar la entrega en curso antes de continuar; B-02 después de integrar B-01 (§3.4) |
| 3 | **Finanzas y cierre** — D-05 / D-07 | B-07, B-05, B-06, B-08, B-11, B-13 | Grupo 2; B-08 después de B-07 |
| 4 | **Contratos y recursos** — D-06 / D-12 | B-09, B-17, B-31 | Modelo de designaciones (grupo 2); B-31 no depende |
| 5 | **Estructura, mantenimiento y movilidad** — D-01 / D-03 / D-08 / D-09 | B-12, B-18, B-25, B-26, B-10, B-14 | B-26 después de B-25; B-14 después de B-01 |
| 6 | **Documentación, tickets e indicadores** — D-07 / D-10 / D-11 | B-15, B-19, B-20, B-21, B-27, B-28, B-29, B-16 | B-16 al final (depende de B-01, B-07, B-21, B-25); B-27 después de B-19 y B-28 |

## 7. Criterios de aceptación

### 7.1 Por grupo

| Grupo | Se considera completado cuando… |
|---|---|
| 1 | El Auditor solo accede a sus procesos asignados (incluida la economía, en lectura) en listados, fichas, URL, búsquedas, contadores, descargas y exportaciones; el Administrador no clasifica tickets, no ve detalle económico ni importes en la bitácora y no ejecuta acciones operativas. |
| 2 | Las designaciones tienen ámbito, vigencia, motivo y auditoría; el Administrador no las recibe; las incompatibilidades se comprueban por operación; sin personal independiente, la operación queda pendiente. |
| 3 | La disponibilidad cumple el ejemplo de D-05 §3.6.1; gasto y pago requieren personas independientes; el cierre financiero lo decide un conciliador; la recepción técnica excluye a todas las personas incompatibles; las incidencias de cada tipo de orden son verificables. |
| 4 | Proveedores con tipo persona o empresa, homologados con alcance, formalización independiente, adendas versionadas; préstamos entre procesos y áreas con aprobación independiente; el Administrador sin facultades operativas en M8/M9. |
| 5 | Ninguna alta usa estructuras inactivas y lo existente puede cerrarse; períodos de indisponibilidad sin solapamientos ni suma con minutos legados; lecturas y QR según D-03/D-09. |
| 6 | Documentos versionados con descargas auditadas; ciclo completo de tickets de D-07; indicadores con definición estable y exportaciones con el mismo alcance que el panel. |

### 7.2 Condiciones para cerrar SIGO 1.1

- Las funcionalidades P0 del alcance académico están implementadas y verificadas.
- No quedan brechas críticas de autorización, acceso o separación de funciones.
- Las operaciones financieras no generan disponibilidades incorrectas ni duplican importes.
- Las reglas de cierre técnico y financiero son comprobables.
- Las pruebas automatizadas y las pruebas de integración relevantes son satisfactorias.
- Las migraciones y los datos históricos se conservan sin alteraciones indebidas.
- La documentación coincide con el comportamiento implementado.
- Las decisiones que requieren aprobación institucional han sido ratificadas.

No se fija fecha de finalización: depende de la integración del trabajo en curso, de las pruebas y de la
ratificación del asesor.

## 8. Estado de validación

| Grupo | Implementación | Pruebas automatizadas (SQLite) | Integración (Percona aislado) | Revisión | Ratificación formal |
|---|---|---|---|---|---|
| 1 — Seguridad y alcance | B-01, B-22 y B-24 implementadas; B-23 y B-30 con ajustes (valor contractual visible y facultades del Administrador en M6/M8, acuerdo 5) | Satisfactorias en la regresión de la Ronda 0 | Pendiente (Etapa C) | Auditoría funcional del 2026-12-01 | Pendiente |
| 2 — Designaciones | B-02, B-03 y B-04 integradas (`1558e0a`) | Satisfactorias | Pendiente (Etapa C) | Auditoría funcional del 2026-12-01 | Pendiente |
| 3 — Finanzas y cierre | B-05 y B-13 implementadas; B-06 y B-11 con ajustes; B-07 y B-08 parciales por decisiones D-13 a D-27 | Satisfactorias | Pendiente (M10.1–M10.5: comparaciones exactas verificadas) | Auditoría funcional del 2026-12-01 | Pendiente |
| 4 — Contratos y recursos | B-09 con ajustes; B-31 integrada, PARCIAL (opción B sin programar); B-17 parcial (D-12 §8) | Satisfactorias | Pendiente (concurrencia de reservas no ejecutada) | Auditoría funcional del 2026-12-01 | Pendiente |
| 5 — Estructura, mantenimiento y movilidad | B-10, B-12, B-14 y B-26 implementadas; B-18 con ajustes; B-25 parcial (acuerdo 28) | Satisfactorias | Pendiente | Auditoría funcional del 2026-12-01 | Pendiente (incluye nueva ratificación de D-01) |
| 6 — Documentación, tickets e indicadores | B-19 implementada; B-20 y B-28 con ajustes; B-15, B-16 y B-27 parciales; B-21, B-29, B-32 y B-33 no implementadas | Satisfactorias para lo implementado | Pendiente | Auditoría funcional del 2026-12-01 | Pendiente |

«Satisfactorias» se refiere a la regresión SQLite `:memory:` de la Ronda 0 (ver `AVANCE_B26.md` y el respaldo de la ronda). No sustituye las certificaciones de la Etapa C.

**Revisiones:**

1. Revisión de coherencia entre las brechas, las doce decisiones y los requisitos P0: **realizada el 2026-11-29**
   (§9–§11). Añadió B-30 y B-31.
2. Evaluación de la entrega de D-04/D-05/D-07 con esta matriz: qué se completó, qué falló y qué debe corregirse.
   Pendiente hasta que termine el trabajo en curso.

## 9. Trazabilidad de los 90 requisitos P0

Revisión del 2026-11-29, exclusivamente documental y de lectura del código; no se ejecutaron pruebas ni se leyó
el worktree del trabajo en curso.

### 9.1 Criterios de la matriz

| Columna | Valores |
|---|---|
| Implementación | **Completa**: el criterio del RF existe en el código. **Parcial**: falta parte del criterio. **Pendiente**: no existe. Una brecha que afecta a las reglas 1.1 se registra aparte y no convierte el criterio en «Completa» o «Parcial» por sí sola, salvo cuando contradice el propio criterio. |
| Evidencia | Clase, columna o enlace que respalda el criterio. |
| Brechas | Brechas abiertas que afectan al RF. «(T)» marca dependencia del trabajo en curso de D-04/D-05/D-07. |
| Prueba | **Existente**: hay archivos de prueba del comportamiento, satisfactorios en la ejecución del 2026-11-28, **sin reejecutar** en esta revisión; la asociación se hizo por archivo y módulo, no inspeccionando cada caso. **Pendiente**: no se identificó prueba. **Fallida**: falló en la última ejecución. Las pruebas existentes cubren el comportamiento actual, no las reglas nuevas de 1.1. |
| Verificación | **Código**: comprobado en el código durante esta revisión. **Registro**: tomado del registro de requisitos o de revisiones anteriores; requiere inspección para confirmarlo. **Inspección**: hay una duda concreta, descrita en §11.2. |
| Estado final | **Pendiente**: ningún RF está validado. **Pendiente (candidato)**: criterio completo, sin brechas abiertas y con pruebas existentes; puede validarse con las pruebas de aceptación. |

### 9.2 Matriz

| RF | Módulo | Implementación | Evidencia | Brechas | Prueba | Verificación | Estado final |
|---|---|---|---|---|---|---|---|
| RF-001 | M1 | Completa | Autenticación con limitación de intentos | — | Existente (`AutenticacionTest`) | Registro | Pendiente (candidato) |
| RF-002 | M1 | Completa | Enum `Rol` con cuatro roles | B-23 | Existente (`RolTest`) | Código | Pendiente |
| RF-003 | M1 | Completa | `EnviarAccesoUsuario`, `InvitacionUsuario` (corrección de transporte sin commit) | — | Existente (`InvitacionUsuarioTest`; `EnvioCorreoTest` sin commit) | Código | Pendiente (candidato) |
| RF-004 | M1 | Completa | `ProtegerUltimoAdministrador` | — | Existente (`GestionUsuariosTest`) | Código | Pendiente (candidato) |
| RF-005 | M1 | Parcial | `proceso_usuario` y scopes; Auditor global en cinco Policies | B-01, B-02, B-23 | Existente (comportamiento anterior a 1.1) | Código | Pendiente |
| RF-006 | M2 | Completa | Áreas y procesos en entidades distintas (F1.1) | — | Existente (`ProcesosSubareasTest`, `GestionAreasTest`) | Registro | Pendiente (candidato) |
| RF-007 | M2 | Completa | `GuardarFicha`, `CambiarEstado` | — | Existente (`ProcesosSubareasTest`) | Código | Pendiente (candidato) |
| RF-008 | M2 | Completa | Procesos como registros, sin lista fija | — | Existente (`ProcesosSubareasTest`) | Registro | Pendiente (candidato) |
| RF-009 | M2 | Completa | Subáreas de un nivel con padre permanente | — | Existente (`ProcesosSubareasTest`) | Registro | Pendiente (candidato) |
| RF-010 | M2 | Completa | `OpcionesFicha` | — | Existente (`ProcesosSubareasTest`) | Registro | Pendiente (candidato) |
| RF-011 | M2 | Parcial | `CambiarAcceso`, `GestionarAprobadorArea`; sin designaciones de D-04 | B-04 (T) | Existente (aprobador técnico) | Código | Pendiente |
| RF-012 | M2 | Parcial | Inactivación con historia; altas y cierres según D-01 incompletos | B-12, B-18 | Existente (comportamiento anterior) | Código | Pendiente |
| RF-014 | M3 | Completa | `GuardarTipoActivo` | — | Existente (`TiposActivoTest`) | Código | Pendiente (candidato) |
| RF-015 | M3 | Completa | `GuardarActivo` con código permanente | — | Existente (`ActivosTest`) | Código | Pendiente (candidato) |
| RF-016 | M3 | Completa | `ValidarActivo`: subárea del mismo proceso | — | Existente (`ActivosTest`) | Registro | Pendiente (candidato) |
| RF-017 | M3 | Completa | Columnas `ubicacion`, `marca`, `modelo`, `numero_serie`, `especificaciones` | — | Existente (`ActivosTest`) | Código | Pendiente (candidato) |
| RF-018 | M3 | Completa | Inactivación con `HistorialTecnicoActivo` | B-12 | Existente (`ActivosTest`) | Registro | Pendiente |
| RF-021 | M4 | Completa | `GestionarAplicacion`, `aplicaciones_catalogo` | — | Existente (`AplicabilidadCatalogoTest`) | Código | Pendiente (candidato) |
| RF-022 | M4 | Completa | Versiones con criterios | — | Existente (`PlantillasCatalogoTest`) | Registro | Pendiente (candidato) |
| RF-023 | M4 | Completa | Columnas de periodicidad (tiempo, uso y combinación) | — | Existente (`PlantillasCatalogoTest`) | Registro | Pendiente (candidato) |
| RF-024 | M4 | Completa | Reglas de aplicabilidad sin activo | — | Existente (`AplicabilidadCatalogoTest`) | Registro | Pendiente (candidato) |
| RF-025 | M4 | Completa | `catalogo_actividades` separado de `actividades` | — | Existente (`PlantillasCatalogoTest`, `MigracionCatalogoTest`) | Código | Pendiente (candidato) |
| RF-026 | M4 | Completa | `ValidarPlantilla` | — | Existente (`PlantillasCatalogoTest`) | Código | Pendiente (candidato) |
| RF-027 | M6 + M4 | Parcial | `GenerarOcurrencia` idempotente, solo por tiempo | B-10 | Existente (`ProgramacionPreventivaTest`) | Código | Pendiente |
| RF-030 | NAV | Completa | `/despacho`, `ContextoDespacho` | — | Existente (`DespachoTest`) | Código | Pendiente (candidato) |
| RF-031 | NAV | Completa | Recorrido de `ContextoDespacho` | — | Existente (`DespachoTest`) | Registro | Pendiente (candidato) |
| RF-032 | NAV | Completa | Filtro de activos por contexto | — | Existente (`DespachoTest`) | Registro | Pendiente (candidato) |
| RF-033 | NAV | Completa | `ActividadesAplicables` | — | Existente (`DespachoTest`) | Registro | Pendiente (candidato) |
| RF-034 | NAV | Completa | Enlaces «Crear orden de trabajo» y «Crear proyecto» desde el despacho | — | Existente (`DespachoTest`) | Código | Pendiente (candidato) |
| RF-035 | NAV | Completa | Acciones mostradas según Policies | B-01, B-22, B-30 | Existente (`DespachoTest`) | Código | Pendiente |
| RF-037 | M5 | Completa | `CrearOperacion` con proceso; el tipo se deduce de relaciones | B-30 | Existente (`CreacionOrdenesTest`) | Inspección | Pendiente |
| RF-038 | M5 | Completa | `EstadoOperacion` | — | Existente (`EstadoOperacionTest`, `CicloDeVidaOperacionTest`) | Código | Pendiente (candidato) |
| RF-039 | M5 | Completa | `VerificarPlanificacion`, `GestionarTarea`, reservas | B-30 | Existente (`GestionOperacionesTest`, `TareasActividadTest`) | Registro | Pendiente |
| RF-040 | M5 | Completa | `SolicitarAutorizacion` | B-04 (T), B-30 | Existente (`AutorizacionOrdenesTest`) | Código | Pendiente |
| RF-041 | M5 | Completa | `RequisitosOrden` exige autorización vigente | — | Existente (`AutorizacionOrdenesTest`) | Código | Pendiente (candidato) |
| RF-042 | M5 | Completa | `EstadoSolicitudAutorizacion::Devuelta` | — | Existente (`AutorizacionOrdenesTest`) | Código | Pendiente (candidato) |
| RF-043 | M5 | Completa | `GestionarTarea`, `RegistrarSeguimientoActividad`, `ArchivosPrivados` | B-15 | Existente (`TareasActividadTest`, `SeguimientoActividadTest`, `AlmacenamientoEvidenciasTest`) | Código | Pendiente |
| RF-044 | M5 | Completa | `SolicitarRecepcion`, `DecidirRecepcion` | B-11 (T) | Existente (`RecepcionOrdenesTest`) | Código | Pendiente |
| RF-045 | M5 | Parcial | `VerificarCierreOperacion`; `FinanzasNoDisponibles` vinculada (§10) | B-07 (T), B-08 (T), B-13 | Existente (comprueban el bloqueo) | Código | Pendiente |
| RF-046 | M5 | Completa | Transiciones, `CancelarActividadesDeOperacion`, `CancelarReservasPendientes` | — | Existente (`ReprogramacionOperacionTest`, `CancelacionReservasM94Test`) | Código | Pendiente (candidato) |
| RF-047 | M5 | Completa | `ResolverContextoOperacion` | — | Existente (`CreacionOrdenesTest`) | Registro | Pendiente (candidato) |
| RF-048 | M6 | Completa | `GuardarPlanMantenimiento` | B-30 | Existente (`PlanesMantenimientoTest`) | Código | Pendiente |
| RF-049 | M6 | Parcial | `ProgramarMantenimiento`, solo por tiempo | B-10, B-30 | Existente (`ProgramacionPreventivaTest`) | Código | Pendiente |
| RF-050 | M6 | Completa | `DerivarTicketCorrectivo`, `RegistrarMantenimientoCorrectivo` | B-30 | Existente (`CorrectivosTest`, `DerivacionM73Test`) | Código | Pendiente |
| RF-051 | M6 | Completa | `GuardarIntervencion` (solo Operador responsable) | B-26 | Existente (`IntervencionesTest`) | Código | Pendiente |
| RF-052 | M6 | Completa | `ListadoPlanes`, `ReporteMantenimiento` | — | Existente (`ProgramacionPreventivaTest`, `ReporteMantenimientoTest`) | Registro | Pendiente (candidato) |
| RF-053 | M6 | Completa | `HistorialTecnicoActivo` | — | Pendiente | Inspección | Pendiente |
| RF-056 | M7 | Completa | `RegistrarTicket` | — | Existente (`TicketsM71Test`) | Código | Pendiente (candidato) |
| RF-057 | M7 | Completa | `ClasificarTicket` | B-22 | Existente (`TicketsM71Test`) | Código | Pendiente |
| RF-058 | M7 | Completa | `DerivarTicketCorrectivo`, `VincularTicketProyecto` | — | Existente (`DerivacionM73Test`, `SeguimientoM85Test`) | Código | Pendiente (candidato) |
| RF-059 | M7 | Completa | `IniciarAtencionTicket`, `RegistrarSeguimientoTicket` | — | Existente (`SeguimientoM72Test`) | Código | Pendiente (candidato) |
| RF-060 | M7 | Parcial | `DecidirVerificacionTicket`, `VigenciaResolucionTicket` | B-18, B-19, B-20, B-27, B-28 | Existente (`ResolucionM74Test`) | Código | Pendiente |
| RF-062 | M8 | Completa | `CrearProyecto` | — | Existente (`ProyectosM81Test`) | Código | Pendiente (candidato) |
| RF-063 | M8 | Completa | `ModalidadProyecto` | — | Existente (`ProyectosM81Test`) | Código | Pendiente (candidato) |
| RF-064 | M8 | Completa | `GestionProveedores` (solo Administrador) | B-09 | Existente (`ContratosM82Test`) | Código | Pendiente |
| RF-065 | M8 | Completa | `GestionContratos`; `fecha_inicio`, `fecha_vencimiento`, versiones | B-09 | Existente (`ContratosM82Test`) | Código | Pendiente |
| RF-066 | M8 | Completa | `EntregableProyecto`, `GestionCronograma` | — | Existente (`CronogramaM83Test`) | Código | Pendiente (candidato) |
| RF-067 | M8 | Completa | `AsignacionEjecutor` | — | Existente (`CronogramaM83Test`) | Código | Pendiente (candidato) |
| RF-068 | M8 | Completa | Pago contractual sobre gasto confirmado (M10.4) | B-05 (T), B-06 (T) | Existente (`PagosM104Test`) | Registro | Pendiente |
| RF-069 | M8 | Completa | `DecidirPresentacion` | — | Existente (`RecepcionGarantiasM84Test`) | Código | Pendiente (candidato) |
| RF-072 | M9 | Completa | `CrearRecurso`; `TipoRecurso` individual y por cantidad | — | Existente (`CatalogoRecursosM91Test`) | Código | Pendiente (candidato) |
| RF-073 | M9 | Completa | `CrearReserva`, `ValidarReservasEnPeriodo` | — | Existente (`MotorReservasM92Test`, `ReservasConcurrenciaHttpE23BTest`); Percona pendiente | Código | Pendiente (candidato) |
| RF-074 | M9 | Completa | Reserva vinculada a orden y actividad | B-17 | Existente (`MotorReservasM92Test`, `IntegracionReservasOperacionesTest`) | Código | Pendiente |
| RF-075 | M9 | Completa | `CambiarEstadoReserva`, `MovimientoReserva` | — | Existente (`EntregaDevolucionM93Test`) | Código | Pendiente (candidato) |
| RF-076 | M9 | Completa | `ReglasRecurso`, `InactivarRecurso` | — | Existente (`EntregaDevolucionM93Test`) | Registro | Pendiente (candidato) |
| RF-077 | M9 | Completa | `CancelarReservasPendientes` | — | Existente (`CancelacionReservasM94Test`) | Código | Pendiente (candidato) |
| RF-079 | M10 | Completa | `CrearPresupuesto` (uno por orden) | B-03 (T), B-23 | Existente (`PresupuestosM101Test`) | Código | Pendiente |
| RF-080 | M10 | Completa | Versiones inmutables; aprobado = última aprobada | — | Existente (`VersionesAutorizadasM101Test`, `InmutabilidadVersionesM101Test`) | Código | Pendiente (candidato) |
| RF-081 | M10 | Completa | `CrearCompromiso`, `VincularContratoCompromiso` | B-07 (T) | Fallida (1 caso en `ContratosCompromisosM102Test`, §9.4); resto existente | Código | Pendiente |
| RF-082 | M10 | Completa | `GestionGastos`, `AdjuntarComprobanteGasto` | B-05 (T) | Existente (`GastosM103Test`) | Código | Pendiente |
| RF-083 | M10 | Completa | `GestionPagos` | B-06 (T) | Existente (`PagosM104Test`) | Código | Pendiente |
| RF-084 | M10 | Completa | `ConciliacionEconomica` | B-07 (T) | Existente (`ConciliacionM105Test`) | Código | Pendiente |
| RF-085 | M10 | Parcial | `AutorizacionPresupuestaria` sobre el motor M5.3; regla institucional pendiente | B-04 (T) | Existente (`AutorizacionPresupuestariaM101Test`) | Registro | Pendiente |
| RF-086 | M10 | Parcial | `GestionCierreFinanciero` registra solicitudes; `decidirCierreFinanciero` deniega siempre | B-08 (T) | Existente (comprueban el bloqueo, `VigenciaCierreFinancieroE23CTest`) | Código | Pendiente |
| RF-087 | M10 | Parcial | Catálogo `Moneda` elegido por presupuesto; sin moneda configurada de la organización | — | Existente (pruebas M10) | Inspección | Pendiente |
| RF-088 | M11 | Parcial | `PanelOperativo` con alcance global del Auditor e importes para el Administrador | B-01, B-23 | Existente (`PanelOperativoTest`, `IntegridadPanelM111Test`) | Código | Pendiente |
| RF-089 | M11 | Parcial | Informe «Actividades y cumplimiento operativo»; metas sin definición estable | B-16 | Existente (pruebas de informes) | Inspección | Pendiente |
| RF-090 | M11 | Completa | `ReporteMantenimiento` y panel | B-16 | Existente (`ReporteMantenimientoTest`) | Registro | Pendiente |
| RF-091 | M11 | Parcial | Avance físico: `IndicadoresEntregablesProyecto`; financiero: `FinanzasProyectoNoDisponibles` vinculada | B-16 | Existente (`SeguimientoM85Test`) | Código | Pendiente |
| RF-092 | M11 | Completa | `IndicadoresEconomicos` | B-07 (T), B-23 | Existente (`IndicadoresEconomicosTest`) | Código | Pendiente |
| RF-093 | M11 | Completa | `PanelOperativo`, `ReporteReservas` | B-01 | Existente (`PanelOperativoTest`) | Registro | Pendiente |
| RF-094 | M11 | Completa | `GeneradorPdf`, `GeneradorXlsx` | B-01, B-23 | Existente (`PrecisionXlsxTest`, `LecturaDocumentosTest`, `SeguridadReportesTest`) | Código | Pendiente |
| RF-097 | SRV | Completa | `RegistrarAuditoria`, `eventos_auditoria` | B-24 | Existente (varias) | Código | Pendiente |
| RF-098 | SRV | Completa | `ArchivosPrivados` | B-15 | Existente (`AlmacenamientoEvidenciasTest`) | Código | Pendiente |
| RF-099 | SRV | Parcial | Inactivación con historia; altas y cierres según D-01 incompletos | B-12, B-18 | Existente (comportamiento anterior) | Registro | Pendiente |
| RF-100 | SRV | Parcial | Procesos, tipos de activo y plantillas configurables; sin catálogo de tipos de orden | — | Existente | Inspección | Pendiente |
| RF-102 | SRV | Completa | Form Requests, Policies y asignación masiva explícita | — | Existente (pruebas de manipulación por módulo) | Registro | Pendiente (candidato) |
| RF-103 | SRV | Parcial | Pruebas de migración por módulo; migraciones correctivas de M10.1–M10.5 sin decidir | — | Existente (`MigracionesM1Test` a `M6`, migraciones por módulo) | Código | Pendiente |
| RF-104 | M1 | Completa | `PerfilController`, `CambiarContrasenaSolicitud`, `ContrasenaController` | — | Existente (`PerfilTest`, `RecuperacionContrasenaTest`) | Código | Pendiente (candidato) |
| RF-105 | M8 + M1 | Parcial | Proveedores sin cuentas de acceso; sin tipo persona o empresa | B-31 | Pendiente | Código | Pendiente |

### 9.3 Respuestas a las cuatro preguntas

| Pregunta | Respuesta verificable (2026-11-29) |
|---|---|
| ¿Cuántos P0 están completamente implementados? | **73 de 90** tienen el criterio funcional implementado; **46** de ellos no tienen además brechas abiertas. **17** son parciales y **ninguno** está pendiente de implementación. |
| ¿Cuántos tienen pruebas satisfactorias? | **87** tienen pruebas existentes que pasaron el 2026-11-28 (sin reejecutar); **2** no tienen prueba identificada (RF-053, RF-105) y **1** tiene un caso fallido (RF-081). **Ninguno** tiene pruebas de aceptación de 1.1: **0 validados**; **45** son candidatos a validación. |
| ¿Qué brechas impiden completar una operación de principio a fin? | **B-08** (ninguna orden puede finalizar) y **B-13** (órdenes generales y preventivas); además **B-07** para que la conciliación sea correcta y **B-04** para disponer de las personas independientes. Detalle en §10. |
| ¿Qué depende del trabajo en curso o de ratificación? | **13 P0** dependen del trabajo en curso: RF-011, 040, 044, 045, 068, 079, 081, 082, 083, 084, 085, 086 y 092. **Todos** dependen de la ratificación formal de sus decisiones; los parámetros institucionales de §4 afectan expresamente a RF-012/099 (nueva ratificación de D-01), RF-049 (unidades y umbral de lecturas), RF-057/060 (SLA y plazo de reapertura), RF-064/065/105 (documentos externos), RF-083/086 (evidencias y poscierre) y RF-085 (regla de autorización presupuestaria). |

### 9.4 Prueba fallida del 2026-11-28

`ContratosCompromisosM102Test::test_contrato_nuevo_con_presupuesto_no_se_formaliza_sin_cobertura_activa_autorizada`
falló por usar la fecha UTC (`now()->toDateString()`) frente a la fecha civil de Honduras entre las 18:00 y las
24:00. El árbol de trabajo contiene una corrección local que usa `Operacion::hoy()`. **No se ha ejecutado ni
integrado**: el fallo sigue documentado hasta comprobarlo. Los otros dos cambios locales de M10 (`GastoController`
y una prueba nueva en `GastosM103Test`) corresponden a la corrección del selector de compromisos de la rama actual,
también sin ejecutar.

## 10. Bloqueos de una demostración completa

Recorrido exigido: registrar → autorizar → ejecutar → verificar → conciliar → finalizar.

| Etapa | Situación en el código (comprobada) | Brecha |
|---|---|---|
| Registrar y planificar | Disponible (Supervisor; hoy también el Administrador). | B-30 |
| Autorizar | Disponible con aprobador técnico designado distinto del solicitante. | B-04 para las designaciones económicas |
| Ejecutar | Disponible: actividades, tareas, evidencias e intervención técnica del Operador. | — |
| Verificar (recepción) | Disponible; la incompatibilidad no incluye aún a todas las personas de D-07. | B-11 |
| Incidencias | Solo verificables en órdenes **correctivas** y de **proyecto**; en órdenes generales y preventivas `IncidenciasDeOrden` devuelve siempre «no verificable». | **B-13** |
| Conciliar | La conciliación y la solicitud de cierre financiero existen; la disponibilidad aún no contempla «cumplido». | B-07 |
| Finalizar | **Imposible para todas las órdenes**: `AppServiceProvider` vincula `ControlFinancieroOrden` a `FinanzasNoDisponibles`, que devuelve siempre «no verificable», y `OperacionPolicy::decidirCierreFinanciero` deniega a todos. | **B-08** |

**Consecuencia:** hoy una demostración llega como máximo a una orden en revisión con recepción conforme y solicitud
de cierre financiero registrada. Resuelta B-08, solo podrían finalizarse órdenes correctivas o de proyecto; las
preventivas, núcleo de M6, seguirán bloqueadas hasta resolver B-13. La demostración necesita además usuarios
distintos para cada función incompatible (solicitante, aprobador, Operador, revisor y conciliador).

## 11. Hallazgos de la revisión de coherencia

### 11.1 Comprobados en el código

| Hallazgo | Tratamiento |
|---|---|
| Facultades operativas del Administrador en M5 y M6 sin identificador | **B-30** (§3.3). |
| D-06 decide un tipo explícito de proveedor (persona o empresa), pero la tabla `proveedores` no lo tiene | **B-31**. RF-105 pasa a parcial. |
| La finalización depende de dos bloqueos independientes (finanzas e incidencias), no solo de RF-086 | Registrado en §10; B-13 sin diseño técnico es el bloqueo más largo. |
| El despacho ya ofrece crear orden, correctivo, proyecto y ticket; las instrucciones del proyecto describen F1.4 con las acciones de registro «Próximamente» | Inconsistencia documental fuera del alcance autorizado; se señala para actualizar esas instrucciones cuando se autorice. |
| Los tres archivos de M10 antes sin identificar | Identificados (§9.4); siguen sin ejecutar ni integrar. |

### 11.2 Pendientes de inspección (sin brecha asignada)

No se asigna brecha porque no hay una decisión funcional que el código incumpla, o porque la duda requiere leer
más código o la intención del requisito.

| RF | Duda |
|---|---|
| RF-037 | La orden no tiene un campo de tipo; el tipo (general, preventiva, correctiva, de proyecto) se deduce de sus relaciones. Confirmar si eso satisface «crear orden con proceso y tipo». |
| RF-053 | `HistorialTecnicoActivo` existe, pero el despacho ofrece «Consultar historial técnico completo» como «Próximamente» y no se identificó una prueba propia. |
| RF-087 | Las monedas son un catálogo elegido por presupuesto; no hay moneda configurada de la organización. Ninguna decisión D-xx lo trata. |
| RF-089 | Hay un informe de cumplimiento operativo, pero «metas» no tiene definición estable en D-11. |
| RF-100 | Procesos, tipos de activo y plantillas son configurables; no se identificó un catálogo de «tipos de gestión» de órdenes. |

### 11.3 Coherencia entre decisiones, requisitos y brechas

- Cada una de las 31 brechas remite al menos a una decisión y aparece en el orden de implementación (§6).
- Ninguna de las 12 decisiones contradice un RF P0. Las reglas que restringen un RF (Auditor por procesos,
  Administrador sin economía ni triage) son restricciones de D-02 confirmadas, no contradicciones.
- No se marca ninguna brecha como resuelta por estar asignada al trabajo en curso: B-03 a B-08 y B-11 siguen
  pendientes hasta evaluar su entrega con esta matriz.
