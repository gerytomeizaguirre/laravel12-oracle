# Auditoría B-19 a B-31 — Etapa A de SIGO 1.1

Base examinada: `2abfb9729895d9aaf6ef174b06822ca78b66edbf`. Fuente de los títulos y criterios: `docs/CIERRE_FUNCIONAL_SIGO_1_1.md` §3.2, filas B-19 a B-31. Esta es una inspección de código y pruebas existentes; ninguna brecha de esta tabla se implementó durante la auditoría.

| Brecha | Requisito exacto | Estado | Evidencia en código | Pruebas existentes | Pendiente | Dependencias | Prioridad |
|---|---|---|---|---|---|---|---|
| B-19 | Reapertura por el solicitante dentro de 7 días | No implementada | `TicketPolicy::reabrirResolucion` delega en `verificarResolucion`; no concede la acción al solicitante | `ResolucionM74Test` cubre el ciclo actual | Ruta, Action, plazo y efecto sobre la orden | D-07 §4.2 | Media |
| B-20 | Cierre sin intervención con verificación independiente | No implementada | `DecidirVerificacionTicket` verifica resoluciones existentes; no hay propuesta sin intervención | `ResolucionM74Test` prueba verificación ordinaria | Propuesta motivada y verificación ajena | D-07 §4.4.2 | Media |
| B-21 | SLA configurable, esperas y ciclos; textos que citan D-03 | Parcial y bloqueada | `ReporteTickets` y `TendenciasTickets` informan que no calculan SLA y citan D-03; los tickets sí tienen prioridad | `ResolucionM74Test`, pruebas de reportes y tendencias cubren métricas actuales, no SLA | Parámetros aprobados, esperas, ciclos y referencia documental correcta | D-07 §4.4.4; valores institucionales | Media |
| B-22 | Triage sin Administrador | No implementada | `TicketPolicy::gestiona` incluye `Rol::Administrador`; clasificación y asignación la usan | `TicketsM71Test` cubre permisos actuales | Retirar capacidad operativa en Policy, Action y rutas, conservar lectura | D-07, A-03 | Crítica |
| B-23 | Administrador sin detalle económico | Parcial | `Rol::permite('presupuestos.consultar')` incluye Administrador y `PanelOperativo` condiciona cifras a ese permiso; B-03 ya retira gestión económica | `PermisosPresupuestosM101Test`, `PanelOperativoTest` | Restringir detalle por Policy, consultas, HTML, descarga y exportación | D-02, A-04; coordinar con B-03 | Crítica |
| B-24 | Bitácora con campos económicos ocultos al Administrador | No implementada | `RegistrarAuditoria` conserva eventos; no hay proyección de lectura que oculte importes según actor | Pruebas de auditoría existentes no demuestran redacción para Administrador | Proyección por campo sin alterar evento original | B-23; diseño técnico pendiente | Crítica |
| B-25 | Períodos de indisponibilidad por activo | No implementada | `IntervencionMantenimiento` persiste `indisponibilidad_minutos`; no hay tabla de períodos por activo | `IntervencionesTest` prueba los minutos manuales | Períodos con inicio y fin reales, fecha de registro y control de solapamiento | D-03, A-08; diseño técnico pendiente | Media |
| B-26 | Intervenciones vinculadas al período | No implementada | `GuardarIntervencion` acepta minutos libres y `IntervencionMantenimiento` no vincula período | `IntervencionesTest` cubre el legado | Vínculo y cálculo sin sumar dos veces el valor legado | B-25 | Media |
| B-27 | Primera verificación válida y ciclos de resolución | Parcial | `IndicadoresTicket` usa `cerrado_at` y la conformidad vigente; reconoce que una reapertura sustituye el cierre | `ResolucionM74Test` cubre la verificación actual | Historial de ciclos y primera verificación no rectificada | B-19, B-28; diseño técnico pendiente | Media |
| B-28 | Rectificación de verificaciones de tickets sin orden | Parcial | `ReabrirTicketInvalidado` solo cubre conformidades invalidadas por otra causa | `ResolucionM74Test` | Rectificación independiente para ticket sin orden, motivo y auditoría | D-07 §4.4.8 | Media |
| B-29 | Vigencia de los límites de SLA por ticket | Bloqueada | No hay versión de límites SLA asociada a `Ticket`; `prioridad` por sí sola no define plazo | Pruebas de tickets actuales, sin SLA versionado | Referencia inmutable a parámetros vigentes en creación | B-21 y valores institucionales | Media |
| B-30 | Facultades operativas indebidas del Administrador en M5 y M6 | Parcial | Varias decisiones M5 ya exigen designación; `Rol::permite` aún concede `operaciones.gestionar` y `mantenimiento.gestionar`; `PlanMantenimientoPolicy` acepta Administrador | `GestionOperacionesTest`, `PlanesMantenimientoTest` prueban reglas actuales | Inventario de facultades y retirada selectiva sin quitar administración legítima | D-02, D-04, A-03 | Alta |
| B-31 | Tipo de proveedor: persona individual o empresa | Parcial (código principal implementado) | La matriz antigua decía que faltaba; la migración aditiva `2028_03_02_000001_contratacion_independiente_d06.php`, `ProveedorController` y `proveedores/formulario.blade.php` ya incluyen tipo explícito | `ContratacionIndependienteD06Test` prueba empresa; no demuestra alta de persona ni preservación de históricos sin tipo | Añadir cobertura de ambos tipos y de registros históricos; validar comportamiento de los flujos consumidores | D-06 §2.3–2.4 | Media |

## Hallazgos y límites

- **B-19, B-20, B-27 y B-28** comparten el historial de resolución y verificación. Una pantalla de reapertura no basta: deben preservar ciclos, independencia y efectos sobre órdenes. Agrupar su diseño y sus pruebas de integración.
- **B-21 y B-29** comparten parámetros SLA. No hay base para calcular incumplimientos ni para fijar plazos retroactivos. Los valores institucionales mantienen bloqueada la activación. La mención D-03 de los dos reportes es una referencia incorrecta que deberá corregirse en esa ronda.
- **B-22, B-23 y B-24** son prioritarias por exposición o facultad indebida. B-23 y B-24 requieren una misma política de proyección de información económica; no dividirlas entre agentes que editen las mismas consultas y vistas sin coordinación.
- **B-25 y B-26** constituyen una secuencia: primero períodos reales de indisponibilidad, después su vínculo a intervenciones y compatibilidad con los minutos legados.
- **B-30** requiere una matriz por acción: ya hay restricciones en algunas decisiones M5, pero subsisten permisos administrativos operativos. Retirarlos en bloque podría interrumpir la configuración legítima.
- **B-31** tiene una implementación posterior a la redacción de la matriz, por lo que no debe repetirse su migración. La prueba existente usa `empresa`; completar aceptación de `persona` e históricos antes de declararla completa.

## Orden sugerido para futuras rondas

1. Seguridad: B-22 y B-30; B-23/B-24 en un mismo frente económico coordinado.
2. Tickets: B-19/B-20/B-28 y luego B-27, con una sola arquitectura de ciclos.
3. Activos: B-25 y después B-26.
4. SLA: diseñar B-21/B-29 juntos, activar solo tras aprobar parámetros.
5. Aceptación acotada de B-31: revisar alta de ambos tipos e históricos sin recrear el esquema.

La inspección de estas brechas no equivale a ejecución funcional ni a certificación Percona. No se modificó código de B-19 a B-31.
