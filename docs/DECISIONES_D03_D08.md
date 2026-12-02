# Decisiones D-03 y D-08 — propuesta funcional consolidada (SIGO 1.1)

**Estado:** acordada funcionalmente con el usuario; **pendiente de ratificación formal** por el asesor. No autoriza
desarrollo, migraciones ni cambios sobre datos: cada fase de implementación requiere autorización separada
(`REQUERIMIENTOS_SIGO.md` §7). Se mantiene lo ya confirmado de D-03 para F1.2 (ficha mínima, activo sin subárea,
avería distinta de baja).

**Alcance (A-11):** este documento solo añade medidores y lecturas a D-03. Los demás puntos de D-03 (herencia de
subárea desde el activo, trabajo libre y tipos de gestión, F1.4) siguen en su estado anterior: implementados y
pendientes de validación.

**Trazabilidad (A-08):** RF-019 y RF-054 (lecturas) figuran en el registro con M6; en esta propuesta medidores y
lecturas pertenecen a M3 y su uso para programar a M6. La «duración de indisponibilidad» que también menciona RF-054
se resuelve en §2.5 (A-08).

## 1. Principios

1. **Uso y condición son cosas distintas.** Solo los medidores de uso acumulado alimentan la periodicidad. Los de
   condición (temperatura, presión, vibración) sirven para historial y tendencias, y pueden generar **alertas
   internas** (§3.3), pero nunca trabajo automático. No es un sistema predictivo (coherente con D-11).
2. **Ninguna lectura inválida o en revisión genera decisiones automáticas.**
3. **Sin trabajo retrospectivo.** Una lectura tardía puede revelar un vencimiento, pero no crea órdenes
   retroactivas ni reabre ciclos cerrados.
4. **Crear una orden no reinicia contadores.** El ciclo se reinicia con la intervención conforme.
5. **Sin borrado.** Las correcciones crean revisiones con motivo; la lectura original se conserva.

## 2. D-03 — Activos y medidores

### 2.1 Medidores

| Elemento | Regla |
|---|---|
| Cantidad | Un activo puede tener varios medidores. |
| Tipo | **Uso acumulado** (solo crece; alimenta D-08) o **condición** (informativo). |
| Variable y unidad | Del catálogo cerrado (§2.2); no se admite texto libre. |
| Activo averiado | Admite lecturas diagnósticas, sin cambiar automáticamente su disponibilidad. |
| Activo dado de baja o inactivo | No admite lecturas nuevas. |
| Sustitución o reinicio | Evento formal con lectura final del medidor anterior y lectura inicial del nuevo; el uso acumulado se calcula por tramos, sin perder historia. |

### 2.2 Catálogo de variables y unidades

Catálogo cerrado, ampliable solo por el **Administrador** mediante un procedimiento controlado (como los demás
catálogos de F1.1). Cada variable tiene una unidad, un tipo de medidor y una interpretación definidos. Una variable en
uso se desactiva, no se borra ni cambia de unidad.

| Variable | Unidad | Tipo | Etapa |
|---|---|---|---|
| Horas de funcionamiento | h | Uso acumulado | SIGO 1.1 (código actual `horas_funcionamiento`) |
| Kilometraje | km | Uso acumulado | SIGO 1.1 |
| Temperatura | °C | Condición | SIGO 1.1 |
| Presión | kPa | Condición | SIGO 1.1 |
| Vibración | mm/s RMS | Condición | SIGO 1.1, si existe medición confiable |

### 2.3 Registro y corrección de lecturas

| Acción | Quién |
|---|---|
| Registrar | Supervisor del proceso del activo, u Operador con acceso al proceso y asignado a una orden vigente sobre ese activo. |
| Corregir | Supervisor del proceso, con motivo; la corrección crea una revisión y conserva la original. |
| Revisar lecturas en revisión | Supervisor del proceso, distinto de quien registró la lectura. |
| Consultar | Según el acceso al proceso (Auditor solo lectura). |

Cada lectura guarda: valor, instante de medición (UTC), instante de registro, autor, origen (manual, orden o
intervención) y estado (válida, en revisión, rechazada).

### 2.4 Validación de lecturas

- Un acumulado menor que la lectura anterior, sin reinicio registrado, se **rechaza** al capturarlo.
- Una lectura que contradiga las lecturas anteriores o posteriores queda **en revisión**, aunque su atraso sea de
  minutos.
- Una lectura con más de **72 horas** entre medición y registro (valor inicial configurable) queda **en revisión**.
  La antigüedad nunca la invalida por sí sola.
- Una lectura tardía y cronológicamente coherente puede validarse conforme a la política.

### 2.5 Períodos de indisponibilidad (A-08, RF-054)

**Conceptos distintos:**

| Concepto | Significado |
|---|---|
| Activo averiado | Condición técnica defectuosa; no necesariamente fuera de servicio. |
| Activo indisponible | No puede utilizarse durante un intervalo concreto. |
| Activo dado de baja | Retirado administrativamente del servicio. |

La duración de indisponibilidad tampoco equivale a las horas acumuladas de funcionamiento de D-08.

**Reglas:**

| Elemento | Regla |
|---|---|
| Períodos | Registro independiente por activo, con inicio, final, causa y clasificación programada o no programada. Única fuente oficial para los cálculos nuevos. |
| Instantes | Cada período distingue el instante real de inicio, el instante en que se registró y quién lo registró; igual para el restablecimiento. UTC al guardar; presentación en la zona configurada. |
| Inicio retrospectivo | Requiere justificación y evidencia. |
| Vínculos | Puede asociarse al ticket, la orden o la intervención que lo motivó. Crear un ticket o una orden no abre automáticamente un período. |
| Nuevas intervenciones (M6.3) | Se vinculan al período correspondiente, sin introducir otro tiempo manual que se sume. |
| Estado técnico | No abre ni cierra períodos automáticamente. Las inconsistencias (p. ej., «fuera de servicio» sin período abierto, o al revés) se muestran como advertencias, sin cambiar estados ni fechas. |
| Solapamientos | Prohibidos para un mismo activo, sea cual sea la clasificación. Control de concurrencia: dos usuarios no pueden abrir a la vez períodos superpuestos del mismo activo. |
| Correcciones | Auditadas, conservando los valores anteriores y el motivo. |

> **Nota (2026-12-01):** el acuerdo funcional 28 de `ACUERDOS_FUNCIONALES_SIGO_1_1.md`, pendiente de ratificación formal, exige además evidencia y aprobación independiente para corregir un período (trabajo de B-25). El acuerdo 27 confirma el tratamiento de los datos históricos descrito abajo y la vinculación de B-26 a períodos abiertos.

**Quién abre y cierra:**

| Rol | Facultad |
|---|---|
| Supervisor del proceso | Abre y cierra períodos de activos bajo su alcance. |
| Operador | Abre un período si tiene acceso al proceso y está asignado a una orden vigente sobre ese activo. No lo cierra. |
| Auditor | Solo consulta. |
| Administrador | No abre ni cierra períodos por su rol. |

**Avería sin orden previa (p. ej., nocturna):** el Operador registra un ticket M7 con la hora observada; no abre el
período si carece de una orden vigente. Después, el Supervisor autorizado registra el período con la hora de inicio
acreditada, como inicio retrospectivo justificado.

**Datos históricos:** `indisponibilidad_minutos` de las intervenciones M6.3 existentes se conserva como dato legado
declarado con reglas anteriores. No se convierte automáticamente en períodos (p. ej., una intervención con 180
minutos sigue mostrando esos 180 minutos como dato legado) y los indicadores nuevos usan exclusivamente los períodos
validados, sin sumar ambas fuentes ni atribuir fechas exactas a registros que no las tenían.

**Indicadores:** la disponibilidad porcentual, el MTBF y demás indicadores que requieran datos completos quedan
fuera del alcance inicial hasta que la captura esté validada (D-11).

## 3. D-08 — Periodicidad del mantenimiento

### 3.1 Reglas

| Elemento | Regla |
|---|---|
| Por tiempo | Días, semanas, meses y años de calendario reales, desde la fecha de inicio del plan (como hoy). |
| Por uso | Medidores de uso acumulado con unidad del catálogo. |
| Referencia de uso | Lectura de la **última intervención conforme**; si no existe, la **lectura inicial aprobada** del plan. |
| Tiempo + uso | Combinación explícita y obligatoria; se sugiere «lo que ocurra primero». En ella, la intervención conforme reinicia ambos criterios. |
| Lecturas atrasadas | Se conservan; no crean trabajos retrospectivos. |
| Vencimiento revelado tarde | Se registra la ocurrencia **vencida** y visible, sin orden retroactiva ni reapertura de ciclos cerrados. |
| Ocurrencias omitidas | Permanecen visibles y vencidas (como hoy). |
| Duplicados | Un mismo hito no genera órdenes repetidas: los hitos de uso se identifican por plan y ciclo; con «lo que ocurra primero», el criterio que llegue después en el mismo ciclo no genera otra orden. |

### 3.2 Lectura inicial aprobada

La registra y aprueba el gestor del plan (Supervisor del proceso), con fecha y valor, al activar un plan por uso. Sin
ella, el plan por uso queda bloqueado y no genera trabajo; nunca se presume una referencia en cero.

### 3.3 Alertas de condición (M6)

| Paso | Regla |
|---|---|
| Lectura de condición | Temperatura, presión o vibración, válida (las lecturas en revisión o rechazadas no se evalúan). |
| Umbral superado | Evaluado mediante una regla configurada por medidor. |
| Alerta interna | Aviso al Supervisor del proceso para revisión (D-10). |
| Decisión humana | Descartar con justificación, registrar un ticket o proponer una intervención. |

En SIGO 1.1, una alerta de condición **no** genera automáticamente una ocurrencia, una orden ni una propuesta de
intervención: la propuesta la crea una persona autorizada.

La iniciativa se denomina «Mantenimiento Inteligente SIGO 1.1» y se reparte entre módulos existentes, sin número de
módulo nuevo: M3 (medidores, unidades, lecturas, correcciones), M6 (programación por uso, reglas de condición,
alertas, propuestas) y M11 (tendencias, mantenimiento pendiente, indicadores).

## 4. Compatibilidad con SIGO existente y brechas

| Aspecto | Estado actual | Cambio requerido |
|---|---|---|
| Periodicidad estructurada | F1.3/M6.1: bajo demanda, tiempo, uso, tiempo + uso; unidades de tiempo reales; combinación obligatoria («lo que ocurra primero» o «independientes»). | Ninguno para tiempo. «Independientes» se conserva si hay planes que la usan. |
| Unidades de uso | Enum `UnidadUso` con una sola unidad (`horas_funcionamiento`). | Catálogo administrable que conserve ese código estable. |
| Programación | `ProgramarMantenimiento` solo programa planes por tiempo; los planes por uso se guardan pero no generan trabajo. | Programación por uso a partir de lecturas válidas. |
| Duplicados | UNIQUE (plan, fecha_programada). | Identificador de ciclo para hitos de uso. |
| Medidores y lecturas | No existen. | Medidores, lecturas, revisiones y eventos de reinicio/sustitución. |
| Referencia de uso | No existe. | Lectura de la intervención conforme (M6.3) y lectura inicial aprobada del plan. |
| Asignación Operador–activo | No existe. | No se crea: el permiso se deriva de órdenes vigentes sobre el activo (§2.3). |
| Alertas de condición | No existen. | Reglas de umbral por medidor y alertas internas con decisión humana (§3.3). |
| Indisponibilidad | Solo `estado_tecnico` actual (`EstadoTecnico`: operativo, en mantenimiento, averiado, fuera de servicio) e `indisponibilidad_minutos` declarado a mano en cada intervención M6.3 (`GuardarIntervencion`). Sin intervalos. | Períodos por activo con instantes real y de registro, sin solapamientos y con control de concurrencia; vínculo de las intervenciones nuevas; minutos existentes como dato legado (§2.5). |

### 4.1 Transición

Los planes por uso existentes siguen sin generar trabajo hasta tener medidor y lectura inicial aprobada. Los cambios de
esquema siguen la estrategia de `ARQUITECTURA_SIGO.md` (ampliar, poblar con correspondencias revisadas, validar,
endurecer) y su ejecución sobre datos existentes requiere autorización separada.

## 5. Pendiente de ratificar

- Catálogo inicial y procedimiento de ampliación (incluida la vibración según la confiabilidad de la medición).
- Permisos concretos de registro, corrección y revisión de lecturas.
- Referencia de uso (última intervención conforme o lectura inicial aprobada).
- Umbral de revisión de lecturas atrasadas (72 horas propuesto, configurable).
- Causas admitidas de indisponibilidad y evidencias exigidas para inicios retrospectivos (§2.5).
- Ajuste de la trazabilidad de RF-019/RF-054 a M3 (lecturas) y M6 (programación) en el registro de requisitos.
