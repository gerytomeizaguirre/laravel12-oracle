# Decisiones D-10 y D-11 — propuesta funcional consolidada (SIGO 1.1)

**Estado:** acordada funcionalmente con el usuario; **pendiente de ratificación formal** por el asesor. No autoriza
desarrollo, migraciones ni cambios sobre datos: cada fase de implementación requiere autorización separada
(`REQUERIMIENTOS_SIGO.md` §7). Se conserva la estructura M1–M11: no se crea un módulo de gestión documental ni de
indicadores adicional, y no se añaden dependencias (PDF con dompdf y XLSX con openspout, ya presentes).

## 1. D-10 — Documentos, privacidad y avisos

### 1.1 Archivos

| Elemento | Regla |
|---|---|
| Formatos | JPG, PNG y PDF hasta 10 MB. Sin audio, DWG ni datos médicos. |
| Control de tipo | Se verifica el tipo real por contenido, no solo la extensión; el archivo se trata como contenido no confiable. **Ya implementado** (`getMimeType`, extensión derivada del tipo real): se conserva. |
| Almacenamiento | Privado, con nombre generado (UUID); nunca público ni ejecutable. **Ya implementado**: se conserva. |
| Retención | Sin borrado automático en 1.1. Los plazos formales los define la institución; no se inventan políticas legales. |
| Borrado | No se borran documentos desde la aplicación. |

### 1.2 Clasificación y acceso

Cada documento se clasifica individualmente:

| Clase | Ejemplos | Quién consulta |
|---|---|---|
| Operativa | Evidencias de actividad, ticket o entregable | Quien ve el proceso. |
| Operativa sensible | Evidencias que la regla del tipo marque como sensibles | Quien ve el proceso; acceso registrado. |
| Contractual técnica | Anexos técnicos, especificaciones, actas de entregables | Quien ve el proceso, incluido el revisor técnico M8. |
| Contractual económica | Contrato con condiciones económicas, garantías, comprobantes de gasto y pago | Solo quien ve la economía de esa orden. |
| Personal sensible | Biometría, salud | No admitida en 1.1. |

**Auditor (C-03 resuelta):** consulta en modo de solo lectura, dentro de sus procesos asignados, los documentos de
todas las clases admitidas, incluidos los económicos y contractuales (presupuestos, compromisos, gastos, pagos,
conciliaciones y sus comprobantes). Sin facultades de preparación, aprobación ni modificación; sin visibilidad
económica global por tener el rol; las descargas económicas y contractuales quedan registradas (§1.4). Una
designación excepcional otorgada a otro usuario no amplía el alcance del Auditor.

**Operador:** no accede a documentos económicos ni contractuales económicos.

### 1.3 Versiones

- Una versión nueva no sobrescribe la anterior. La anterior queda **inmutable** y vinculada a la nueva, con autor,
  fecha y motivo de la sustitución.
- Los permisos se comprueban también al descargar versiones anteriores.

### 1.4 Auditoría de accesos

- Se registran las descargas de documentos contractuales y económicos, y los accesos a documentos operativos
  sensibles cuando corresponda.
- La bitácora guarda actor, documento, versión, fecha y resultado; nunca el contenido del archivo.

### 1.5 Avisos internos

| Elemento | Regla |
|---|---|
| Canal | Solo avisos internos en 1.1 (`AvisoInterno`). El correo se reserva para invitación y recuperación de acceso; usarlo para avisos de negocio es una decisión aparte. |
| Contenido | Texto mínimo: sin importes, datos bancarios, tokens, rutas privadas ni nombres de archivo. |
| Momento | Se generan después de confirmar la transacción de base de datos. |
| Duplicados | Un mismo evento no genera avisos repetidos al mismo destinatario. |
| Apertura | Los permisos se comprueban de nuevo cuando el destinatario abre el aviso. |
| Destinatarios | Por designación y rol: aprobador económico o técnico (lo pendiente de aprobar), revisor/conciliador económico (gastos por confirmar y cierres por decidir), revisor técnico (recepciones por decidir), revisor de lecturas (lecturas en revisión, D-03), gestor (lo devuelto o rechazado), Supervisor del proceso (alertas de condición), solicitante (cambios de su ticket). |

### 1.6 Personas externas

Sin cuentas en 1.1 (D-06). Solo los datos mínimos que exija el documento, sin biometría ni datos de salud.

## 2. D-11 — Indicadores oficiales

### 2.1 Reglas comunes

1. **Definición estable.** Cada indicador declara población (una sola entidad: lecturas, alertas, ocurrencias,
   órdenes, tickets o movimientos), fecha de referencia, fórmula y exclusiones. Dos pantallas no pueden dar
   resultados distintos para el mismo período.
2. **Zona horaria.** Las fechas civiles de los informes usan `America/Tegucigalpa`; los instantes se guardan en
   UTC. Los límites de un período civil se convierten a UTC antes de filtrar.
3. **Permisos.** Pantalla, URL directa, descargas, PDF y XLSX usan el mismo alcance autorizado. El Operador no
   recibe indicadores ni importes económicos. El Auditor consulta los indicadores económicos de sus procesos
   asignados, en solo lectura y sin alcance global (C-03).
4. **Comparabilidad histórica.** Se distinguen las operaciones registradas con reglas anteriores cuando la
   diferencia afecte la interpretación. Los datos DEMO no se reescriben.
5. **Sin OEE ni MTBF** en 1.1. El MTBF es candidato para una versión posterior cuando existan lecturas de uso
   fiables y averías vinculadas a cada activo.

### 2.2 Indicadores

| Indicador | Población y fecha de referencia | Fórmula y exclusiones |
|---|---|---|
| Cumplimiento preventivo | Ocurrencias cuya **fecha exigible** pertenece al período. | Ocurrencias cumplidas dentro del plazo ÷ ocurrencias exigibles del período × 100. Solo se excluyen descartes autorizados y justificados; vencidas y omitidas permanecen en el denominador. Una orden terminada tarde no cuenta como cumplimiento oportuno de otro período. |
| Trabajo pendiente | Órdenes no terminales al corte. | Tres cifras, cada orden contada una vez: **pendientes** (total abierto), **vencidas** (incluidas en las pendientes) y **en plazo** (pendientes no vencidas). Nunca se suman vencidas y pendientes. |
| Tiempo de cierre técnico | Órdenes con recepción conforme en el período. | Tiempo desde el inicio definido de la orden hasta su recepción técnicamente conforme. No espera al cierre financiero. |
| Origen de órdenes | Órdenes por fecha de creación. | Conteo por origen real: preventiva, correctiva, general y proyecto, como categorías distintas cuyos totales coinciden con el total de órdenes. |
| Tickets | Tickets por fecha de creación (abiertos) y de resolución (resueltos). | Tiempo hasta la primera atención y hasta la resolución verificada, con marcas temporales específicas. Abiertos y resueltos por separado; los tiempos no se mezclan con el cumplimiento de SLA. |
| Avance de proyecto | Entregables exigibles del proyecto. | Entregables conformes ÷ entregables exigibles. Solo se excluyen los anulados válidamente, con trazabilidad. Separado del avance financiero. |
| Ejecución presupuestaria | Órdenes con economía al alcance, por moneda y sin conversión. | Estimado, autorizado, comprometido vigente, ejecutado (gastado), pagado y liberado como medidas distintas; ningún importe se suma dos veces. |
| Calidad de lecturas | Lecturas por instante de medición. | Lecturas válidas, atrasadas, incoherentes, pendientes de revisión y obsoletas, por separado. |
| Alertas de condición | Alertas por fecha de generación. | Abiertas, descartadas con justificación y convertidas en ticket o propuesta, como indicador independiente de las lecturas. |

### 2.3 Plan de validación de indicadores

**Entornos:** primero SQLite en memoria con datos sintéticos (fórmulas, filtros, permisos y casos límite). Después de
implementar las funcionalidades, compatibilidad con Percona en un entorno de pruebas separado y con datos sintéticos
(SQL, consultas, concurrencia y comportamiento real del motor), con autorización posterior. No se necesita una copia
de la base de producción.

**Principio:** no se crean pruebas destinadas a fallar por funcionalidades que todavía no existen; sus criterios de
aceptación quedan documentados y cada implementación incorpora sus pruebas.

| Etapa | Alcance | Momento |
|---|---|---|
| 1 — Código existente | Indicadores ya calculados por SIGO. | Se preparan con datos sintéticos después de integrar el trabajo en curso de D-04/D-05/D-07. |
| 2 — Funcionalidades nuevas | Indicadores que dependen de reglas aún no implementadas. | Dentro de cada implementación, como pruebas de aceptación. |

**Etapa 1 — casos de aceptación**

| Indicador | Caso |
|---|---|
| Trabajo pendiente | Pendientes, vencidas y en plazo: cada orden se cuenta una vez y las vencidas son un subconjunto de las pendientes. |
| Tiempo de cierre técnico | Se mide hasta la recepción conforme, no hasta el cierre financiero; una recepción devuelta no cuenta. |
| Avance de proyecto | Entregables conformes ÷ entregables exigibles; los anulados válidamente se excluyen. |
| Primera atención de tickets | La clasificación y la asignación no cuentan; cuenta la primera transición a «en atención»; una reapertura no la reemplaza; los cierres sin intervención quedan fuera. |
| Cumplimiento preventivo | Ocurrencias exigibles del período por fecha exigible: terminadas a tiempo, vencidas y omitidas cuentan; solo se excluyen los descartes autorizados. |

**Etapa 2 — criterios de aceptación por implementación**

| Indicador | Caso | Depende de |
|---|---|---|
| Disponibilidad presupuestaria | Compromiso de L 100,000 con L 70,000 cumplidos y L 30,000 liberados: comprometido neto L 70,000 y disponibilidad recuperada L 30,000. | Estado cumplido y liberación parcial (D-05 §3.6.1) |
| Tickets: resolución y SLA | Primera verificación válida no rectificada; ciclos conservados tras reapertura; límites aplicables al crear el ticket; sin límite oficial no hay incumplimiento. | SLA y rectificación (D-07 §4.4.4, §4.4.8) |
| Indisponibilidad | Períodos sin solapamiento; minutos legados de M6.3 excluidos de los cálculos nuevos. | Períodos de indisponibilidad (D-03 §2.5) |
| Seguridad | Auditor limitado a sus procesos, incluida la economía; Administrador sin detalle económico (solo recuentos). | Alcance del Auditor (D-02) y A-04 |
| Exportaciones | PDF y XLSX con exactamente el mismo alcance, filtros, filas y totales que el panel; caracteres españoles; celdas como texto frente a fórmulas. | Informes de M11 |

**Fuera del plan inicial:** el indicador porcentual de disponibilidad de activos y el MTBF, hasta validar la
captura de períodos de indisponibilidad.

**Limitación:** estas pruebas validan la lógica, no la calidad de los datos históricos de producción, que requiere
una evaluación separada.

## 3. Compatibilidad con SIGO existente y brechas

| Aspecto | Estado actual | Cambio requerido |
|---|---|---|
| Formatos, tipo real y nombres | JPG/PNG/PDF hasta 10 MB, tipo por contenido, nombre UUID, almacenamiento privado. | Ninguno; conservar. |
| Clasificación individual | Acceso por tipo de entidad (evidencia, comprobante, documento de contrato o garantía). | Clase por documento, con la distinción contractual técnica y económica. |
| Versiones de documentos | Sin versionado general. | Vínculo inmutable con la versión anterior, autor, fecha y motivo. |
| Auditoría de descargas | No se registran descargas. | Registro de descargas contractuales, económicas y sensibles. |
| Avisos internos | `AvisoInterno` síncrono, texto mínimo y reautorización al abrir. | Destinatarios por designación, generación tras el commit y prevención de duplicados. |
| Panel y economía | `PanelOperativo` (pendientes y vencidas por separado, ocurrencias vencidas) e `IndicadoresEconomicos` (estimado, autorizado, comprometido, gastado). | Definiciones estables de §2.2; pagado y liberado; población por fecha exigible. |
| Tickets y entregables | `IndicadoresTicket` e `IndicadoresEntregablesProyecto`. | Ajustar a las definiciones de §2.2. |
| Lecturas y alertas | No existen (dependen de D-03/D-08). | Indicadores de calidad de lecturas y alertas cuando existan. |
| PDF y XLSX | Dependencias dompdf y openspout instaladas. | Informes con el mismo alcance que la pantalla. |

## 4. Pendiente de ratificar

- Clasificación por documento y qué evidencias operativas son sensibles.
- Destinatarios de avisos por designación.
- Definición del «inicio» de una orden para el tiempo de cierre técnico.
- Marcas de primera atención y resolución verificada de tickets.
- Plazos de retención (cuando la institución los defina).
