# Decisiones D-04, D-05 y D-07 — propuesta funcional consolidada

**Estado:** acordada funcionalmente con el usuario; **pendiente de ratificación formal** por el asesor. No autoriza
desarrollo, migraciones ni cambios sobre datos: cada fase de implementación requiere autorización separada
(`REQUERIMIENTOS_SIGO.md` §7). Los importes de ejemplo son ilustrativos (L = lempiras) y no son límites aprobados.

## 1. Principios comunes

1. **Cuatro roles fijos.** Administrador, Supervisor, Operador y Auditor. Las facultades económicas y técnicas se
   asignan mediante **designaciones**, no mediante roles nuevos.
2. **Designaciones auditadas.** El Administrador asigna y revoca designaciones con motivo; cada cambio queda en la
   bitácora (actor, fecha, designación, ámbito, vigencia). El Administrador **no puede recibir designaciones** ni
   aprobar, confirmar o cerrar movimientos financieros. El principio «administra, pero no decide sobre el negocio»
   es transversal a M1–M11 (A-03, `DECISIONES_D01_D02_D09.md` §2.4).
3. **Separación de funciones por operación.** Las designaciones pueden acumularse en una persona, pero cada decisión
   comprueba las incompatibilidades reales de esa persona **sobre la misma operación** (§5).
4. **Decisiones ligadas a versión o huella.** Toda autorización, confirmación o conformidad se vincula a la versión o
   huella de lo decidido. Si un dato relevante cambia después, la decisión se invalida y se exige una nueva revisión.
5. **Sin borrado ni reescritura.** Los errores se corrigen con anulaciones, reversos o registros nuevos con motivo;
   el registro original y sus autores se conservan.
6. **Sin aprobación automática.** Si no hay una persona independiente disponible, la operación queda pendiente y se
   notifica. Ningún mecanismo salta los controles por falta de personal.

## 2. D-04 — Autoridades y separación de funciones

### 2.1 Designaciones económicas

Se asignan exclusivamente a usuarios con rol **Supervisor**, para un área (y, si corresponde, procesos concretos).

| Designación | Responsabilidades |
|---|---|
| Gestor económico | Prepara presupuestos, registra compromisos y gastos, solicita pagos y registra desembolsos previamente autorizados. |
| Aprobador económico | Autoriza presupuestos y pagos, sujeto a incompatibilidades, límites y ámbito designados. |
| Revisor / conciliador | Confirma gastos, revisa obligaciones, concilia movimientos y decide el cierre financiero. |

- **Operador:** no gestiona M10 (sin borradores de gasto en esta versión).
- **Auditor:** solo lectura, limitado a los procesos asignados explícitamente; sin alcance global implícito.
- **Límites monetarios:** configurables por designación y ámbito cuando la organización fije montos reales. Hasta
  entonces no se habilitan umbrales con valores de maqueta.

### 2.2 Designaciones excepcionales entre áreas

Cuando un área no tenga personas suficientes para cumplir las incompatibilidades, el Administrador puede designar a
Supervisores de otras áreas con:

- **ámbito** (área, procesos u operaciones concretas), **facultad específica**, **vigencia** y **motivo**;
- sin acceso general a las demás operaciones de las áreas involucradas;
- con auditoría de asignación, uso y revocación.

Si aun así no existe una persona independiente, la operación queda pendiente y se notifica.

### 2.3 Compromisos

No requieren una aprobación individual adicional. Su activación exige: presupuesto aprobado vigente, disponibilidad,
autorización de gestión y obligación acreditada (p. ej., contrato u orden de compra).

### 2.4 Reglas de las designaciones (D1–D11; brechas B-02, B-03 y B-04)

**Estado:** acordadas funcionalmente el 2026-11-29, pendientes de ratificación formal. Este apartado recoge
**decisiones**; las brechas técnicas que siguen abiertas se registran en §6, en `AUDITORIA_CRUZADA_DECISIONES.md` y en
`CIERRE_FUNCIONAL_SIGO_1_1.md` §3.4. Ninguna implementación se considera conforme hasta evaluarla con esas reglas.

| ID | Regla acordada |
|---|---|
| D1 | Las designaciones económicas se registran en un modelo propio (`designaciones_economicas`). La designación de aprobadores técnicos por área (`aprobadores_area`, M5.3) se conserva sin cambios. |
| D2 | La aprobación presupuestaria corresponde al aprobador económico designado. La autorización técnica de la orden permanece separada y la sigue decidiendo el aprobador técnico. |
| D3 | No se habilitan límites monetarios en SIGO 1.1, ni como estructura opcional sin uso, hasta contar con montos institucionales aprobados. |
| D4 | Las designaciones excepcionales se limitan a un acto identificable, dentro de una operación y una facultad determinadas, con vencimiento y motivo (§2.4.1). |
| D5 | La separación de funciones se evalúa sobre la participación real registrada de cada persona en cada acto (§5), y se mantiene aunque cambie su función o su designación. |
| D6 | Sin aprobador o revisor independiente elegible, la decisión queda pendiente, con el motivo visible y un aviso al Administrador sin datos económicos sensibles (§2.4.4). Nunca se autoaprueba. |
| D7 | No se generan designaciones automáticamente a partir de los Supervisores existentes. Las necesarias se preparan antes del despliegue. Las aprobaciones y registros anteriores conservan su autor y su validez histórica. |
| D8 | El Auditor consulta la información económica solo de sus procesos asignados, con el permiso de consulta correspondiente y en solo lectura (resolución de C-03). |
| D9 | El Supervisor responsable de una orden consulta su presupuesto sin designación económica, pero no lo gestiona ni lo aprueba por esa sola condición (§2.4.2). |
| D10 | **Diferida:** el diseño de las designaciones contractuales de D-06 se resuelve al implementar B-09. |
| D11 | Cada designación histórica se conserva con sus parámetros. Al perder los requisitos se revoca explícitamente, sin reactivación automática (§2.4.3). |

#### 2.4.1 Designaciones excepcionales por acto (D4)

- Cada excepción identifica un **acto pendiente que ya existe**: una solicitud presupuestaria, un gasto o una
  solicitud de pago.
- No se transfiere a las versiones, solicitudes o actos que lo sustituyan. Cada nueva actuación requiere una
  designación nueva y motivada.
- Se **agota** al decidirse el acto, aunque no haya vencido.
- Mientras esté vigente y sin agotar, permite consultar el expediente económico de la operación vinculada.
- No da acceso a listados generales ni a otras operaciones, y no modifica las asignaciones ordinarias de procesos:
  no crea filas en `proceso_usuario`.
- No exime de las incompatibilidades de §5.

#### 2.4.2 Lectura del Supervisor responsable (D9)

- **Quién:** exclusivamente el Supervisor asignado a la orden en `supervisor_id`, con la cuenta activa y asignación
  vigente al proceso de la orden. Otros Supervisores del área no obtienen esta lectura.
- **Qué incluye:** presupuesto, partidas, importes, versiones, estados, aprobaciones, historial y totales
  presupuestarios de esa orden.
- **Qué no incluye:** gastos y pagos individuales, datos bancarios, contratos, otros expedientes, listados generales,
  ni ninguna facultad de gestión o aprobación.

#### 2.4.3 Revocación (D11)

La designación se revoca explícitamente, con evento y registro en la bitácora, cuando ocurre cualquiera de estas
seis causas:

1. la cuenta se desactiva;
2. el usuario pierde el rol Supervisor;
3. sale del área (designaciones ordinarias);
4. pierde la asignación al proceso designado;
5. la orden designada llega a un estado terminal;
6. en las excepcionales, el acto se agota o la designación vence.

Restituir la cuenta, el rol, el área o el proceso **no** reactiva la designación: hace falta una nueva, motivada. Las
decisiones legítimas tomadas durante la vigencia conservan su validez.

#### 2.4.4 Falta de personal independiente (D6)

- La decisión queda pendiente y la pantalla muestra el motivo («no hay un aprobador económico independiente
  elegible»).
- El Administrador recibe un aviso para designar a alguien. El aviso identifica la orden, pero **no** incluye importes,
  partidas, proveedores ni datos del acto (A-04).

## 3. D-05 — Gestión financiera

### 3.1 Flujo

| Paso | Acto | Responsable |
|---|---|---|
| 1 | Presupuesto preparado | Gestor económico |
| 2 | Presupuesto aprobado | Aprobador económico |
| 3 | Compromiso activado | Gestor, sujeto al presupuesto aprobado (§2.3) |
| 4 | Gasto registrado | Gestor económico |
| 5 | Gasto confirmado | Revisor independiente |
| 6 | Pago solicitado | Gestor económico |
| 7 | Pago autorizado | Aprobador independiente |
| 8 | Desembolso registrado | Gestor, con evidencia del pago efectuado |
| 9 | Conciliación y cierre financiero | Conciliador independiente |

### 3.2 Compromisos: ejecución parcial y estados finales

Cada compromiso conserva por separado su **importe original**, el **importe ejecutado** (gasto reconocido) y el
**importe liberado**, con su historial de movimientos. Ningún estado final debe ocultar una ejecución parcial.

| Estado | Regla |
|---|---|
| Cumplido | Compromiso ejecutado, con gasto reconocido y conformidad contractual cuando corresponda (§3.3). |
| Liberado (saldo) | Saldo no utilizado liberado con justificación y autorización; puede coexistir con una parte ejecutada. |
| Cancelado | Compromiso anulado conforme a una regla explícita, sin gasto reconocido vigente. |

Ejemplo: compromiso de L 100,000 con L 70,000 ejecutados. Se liberan L 30,000, que recuperan disponibilidad, y el
compromiso termina cumplido por L 70,000, sin eliminar el gasto ni el historial original. No se cancelan
compromisos solo para que el cierre funcione.

### 3.3 Conformidad contractual

- Un contrato marcado como terminado **no** demuestra por sí solo que se recibieron conformes todos sus entregables.
- Para compromisos con contrato se exige la **recepción M8 correspondiente** o una **conformidad expresa** del
  aprobador autorizado.
- Para compromisos sin contrato, la confirmación independiente del gasto puede bastar según su tipo.

### 3.4 Pagos: corrección y devolución

Se distinguen dos situaciones:

- **Corrección** de un pago registrado por error.
- **Devolución** real del dinero.

Ambas dejan evidencia, conservan el movimiento original, invalidan saldos y conciliaciones obsoletas cuando
corresponda y siguen el mismo circuito de solicitud y autorización independiente. Ninguna genera gastos negativos
artificiales.

### 3.5 Cierre financiero

Requiere conciliación satisfactoria, obligaciones justificadas (cada compromiso cumplido, liberado con justificación
o cancelado según §3.2) y la decisión de un **conciliador independiente**. Un cierre confirmado no admite nuevos
movimientos económicos ordinarios; las correcciones y devoluciones posteriores siguen §3.7.

### 3.6 Reglas financieras complementarias (A-01)

| Elemento | Regla |
|---|---|
| Moneda | Una moneda por presupuesto, sin conversiones automáticas. |
| Impuestos | Importes totales con impuestos incluidos, sin desglose fiscal obligatorio en SIGO 1.1. |
| Anticipos | Deshabilitados. Cualquier habilitación futura exige una decisión específica. |
| Disponible | Presupuesto autorizado menos el importe neto efectivamente comprometido (§3.6.1). |
| Gasto | Consume el compromiso; no descuenta nuevamente el presupuesto. |
| Pagos parciales | Permitidos dentro del gasto confirmado y autorizado, sin superar su saldo pendiente. |
| «No aplica» | Solo para operaciones sin impacto económico ni obligaciones pendientes. El gestor económico prepara la justificación y un conciliador independiente la verifica y confirma. La ausencia de registros financieros no demuestra por sí sola que no existan obligaciones. |

#### 3.6.1 Importe comprometido y disponibilidad

El importe neto comprometido de cada compromiso es su **importe original menos el importe liberado** (o cero si
está cancelado). Incluye tanto lo ejecutado como lo pendiente todavía reservado, cualquiera que sea su estado:

- **Activo:** cuenta su importe original menos lo liberado.
- **Cumplido:** sigue contando lo ejecutado; pasar a cumplido no devuelve disponibilidad.
- **Liberación de saldo:** solo el importe liberado vuelve a estar disponible.
- **Cancelado:** no cuenta (no tiene gasto reconocido vigente, §3.2).

Ejemplo: presupuesto autorizado de L 100,000 y compromiso original de L 100,000 con L 70,000 ejecutados. Se liberan
L 30,000 y el compromiso queda cumplido: el comprometido neto es L 70,000 y la disponibilidad recuperada es
L 30,000. Calcular la disponibilidad sumando solo los compromisos en estado activo es incorrecto, porque liberaría
por error los L 70,000 al pasar a cumplido.

### 3.7 Correcciones y devoluciones posteriores al cierre (A-02)

| Situación | Tratamiento |
|---|---|
| Cierre financiero confirmado, orden todavía no finalizada | Se puede solicitar una **reapertura financiera** motivada. La decide un conciliador independiente autorizado. Se conserva el cierre anterior y se exige una nueva conciliación. |
| Orden ya finalizada | La orden **no se reabre** (§4). La devolución o corrección se documenta como **ajuste financiero poscierre** vinculado al expediente original, sin alterar el cierre histórico. |

En ambos casos el gestor solicita y otra persona autorizada aprueba; se conservan la evidencia, los movimientos
originales, las referencias y las fechas. Los informes distinguen el cierre originalmente certificado de los
movimientos posteriores y no alteran silenciosamente períodos cerrados.

**Regla funcional, no mecanismo técnico:** el diseño del ajuste poscierre debe proponerse y ratificarse antes de
implementarse. Ninguna implementación debe inventarlo mientras esté pendiente.

## 4. D-07 — Cierre técnico

| Elemento | Regla |
|---|---|
| Solicitud de recepción | La presenta el Supervisor responsable de la orden. |
| Revisor técnico | Supervisor designado e independiente. |
| Incompatibilidades | No puede ser quien solicitó la recepción, el Supervisor responsable ni quien ejecutó actividades de la orden. |
| Conformidad | Decisión sobre la versión del trabajo que incluye la afirmación de no conocer incidencias pendientes sin registrar. Se registra en la recepción existente (sin tabla adicional de declaraciones). |
| Incidencias | SIGO comprueba los tickets vinculados (§4.1). |
| Proyectos | Requieren además la conformidad de los entregables M8 correspondientes. |
| Finalización | El Supervisor finaliza solo cuando las condiciones técnicas y financieras están satisfechas. |
| Orden finalizada | No se reabre: un problema posterior genera un nuevo ticket y, si corresponde, otra orden vinculada. |

### 4.1 Ausencia comprobada frente a información incompleta

El sistema debe determinar, para cada tipo de orden, si la consulta de incidencias es completa:

- información completa y sin incidencias abiertas: requisito satisfecho;
- incidencias pendientes: bloquea;
- información insuficiente: **no verificable** y bloquea, aunque el revisor afirme no conocer problemas.

La afirmación del revisor complementa la verificación automática; nunca la sustituye.

### 4.2 Reapertura de tickets

| Situación | Regla |
|---|---|
| Solicitante inconforme, dentro de **7 días** | Puede solicitar la reapertura con motivo, siempre que la orden relacionada no esté finalizada. |
| Verificador detecta una conformidad invalidada | Puede reabrir con evidencia mientras la orden vinculada no esté finalizada. |
| Han transcurrido más de 7 días | El solicitante registra otro ticket vinculado al anterior. |
| Orden relacionada ya finalizada | No se reabre el expediente original; se registra un ticket nuevo vinculado. Su estado y su recepción histórica permanecen intactos. |
| Ticket cerrado sin orden asociada | Se aplica el plazo de 7 días al solicitante; una verificación inválida puede rectificarse mediante el procedimiento auditado de §4.4.8. |

La reapertura de un ticket relevante de una orden no finalizada invalida la conformidad correspondiente y bloquea la
finalización. El plazo de 7 días es configurable.

### 4.3 Acumulación de funciones técnica y financiera

Una misma persona puede actuar como revisor técnico y como conciliador financiero de una orden, salvo que alguna
incompatibilidad de §5 lo impida (p. ej., si autorizó un pago de esa orden, no la concilia).

### 4.4 Ciclo de incidencias: triage, derivaciones, SLA y revisores (A-05)

Estas reglas aprovechan los flujos existentes de M7 y M5; no los reemplazan.

#### 4.4.1 Triage

- El **Supervisor del proceso** (que supervisa su área y tiene el proceso asignado) clasifica el ticket, verifica su
  prioridad y decide si necesita intervención. El solicitante no fija la prioridad definitiva.
- El **Administrador** pierde por su rol las facultades de clasificar y asignar tickets (A-03).

#### 4.4.2 Cierre justificado sin intervención

Para tickets que no requieren trabajo técnico (p. ej., el problema reportado no existe o la solicitud se resolvió
sin intervención):

1. Desde «pendiente de clasificación», el Supervisor del proceso **propone** el cierre con motivo y evidencia.
2. El ticket pasa a «pendiente de verificación».
3. Un **verificador independiente** revisa la justificación: **conforme** cierra el ticket; **devuelto** lo
   regresa al trámite.

No se crea una orden ficticia. Se registran el motivo, la evidencia y la decisión independiente, y se conserva el
historial. El solicitante conserva la reapertura de §4.2.

#### 4.4.3 Derivaciones

- Un ticket tiene **una derivación principal**: una orden correctiva **o** un proyecto, nunca ambos.
- La orden puede contener varias actividades con distintos responsables.
- Las reasignaciones se conservan en el historial.
- Si aparece un problema independiente que requiere otra orden, se registra un ticket relacionado, sin modificar
  artificialmente la derivación original.
- No hay derivaciones múltiples en SIGO 1.1.

#### 4.4.4 SLA

> **Nota (2026-12-01):** los acuerdos funcionales 13 a 25 de `ACUERDOS_FUNCIONALES_SIGO_1_1.md`, pendientes de ratificación formal, sustituyen esta tabla en cuatro puntos: reloj por calendario de proceso, configuración propuesta y aprobada por Supervisores, versión asignada en la clasificación válida y pausas aprobadas en el SLA de resolución. El acuerdo 24 sustituye también la frase de §4.4.7 sobre el SLA de resolución en los cierres sin intervención. El texto se conserva como antecedente.

| Elemento | Regla |
|---|---|
| Reloj | Horas continuas, 24/7. |
| Prioridades | Las cuatro prioridades existentes de M7 (baja, media, alta, crítica). |
| Límites | En horas, configurables por prioridad. Sin valores institucionales aún: no se fijan 2, 8 o 24 horas ni otros valores por defecto. Sin límite oficial aplicable, no se calcula incumplimiento. |
| Configuración | El Administrador, como función técnica. Auditoría con actor, fecha, valores anteriores, valores nuevos y vigencia. |
| Vigencia | Cada ticket conserva la referencia a los límites aplicables al crearse (versión de configuración o copia de los valores). Si nace con 8 horas y luego se cambia a 4, conserva 8. Si al crearse no había límite oficial, no se le asigna uno retroactivamente. |
| Primera atención | Desde la creación del ticket hasta la primera transición a «en atención» (§4.4.7). |
| Resolución | Desde la creación hasta la **primera verificación válida**, es decir, la primera resolución verificada conforme que no haya quedado rectificada (§4.4.8). |
| Esperas de terceros | No pausan el reloj. Se registran sus fechas de inicio y fin para explicar demoras en los informes. |
| Reapertura | No borra el tiempo de resolución anterior; se conservan los ciclos y el historial para los indicadores (D-11). |
| Efecto | El incumplimiento no bloquea por sí mismo el cierre técnico. |

#### 4.4.5 Revisores técnicos

- Un único modelo de designación técnica (aprobador técnico del área), sin designaciones distintas por tipo de
  trabajo. Las designaciones excepcionales entre áreas se usan cuando falta otro responsable independiente.
- **Recepción M5.4:** el revisor no puede ser quien solicitó la recepción, el Supervisor responsable de la orden ni
  un ejecutor de sus actividades (§4).
- **Mantenimiento preventivo:** tampoco quien registró o ejecutó la intervención (M6.3).
- **Proyectos:** se sigue exigiendo la conformidad de los entregables M8.
- La verificación de tickets ya aplica estas incompatibilidades (`VigenciaResolucionTicket::impedimentoVerificacion`)
  y es la referencia para alinear M5.4.

#### 4.4.6 Tickets de procesos inactivos

Si el ticket existía antes de inactivar el proceso, sus responsables autorizados pueden completar la atención, la
verificación y el cierre (D-01 §1.2). No se crean operaciones nuevas con un proceso inactivo.

#### 4.4.7 Primera atención efectiva

Se mantiene la lógica existente de `IndicadoresTicket`:

- La clasificación y la asignación no cuentan como atención.
- La marca es la **primera transición de «asignado» a «en atención»**, realizada por el Operador responsable
  mediante `IniciarAtencionTicket`. No se exige otra actuación.
- Una reapertura no reemplaza esa primera marca.
- Un ticket cerrado sin intervención (§4.4.2) puede tener resolución verificada sin primera atención técnica: queda
  fuera del indicador de primera atención y se muestra aparte; el SLA de resolución sí se le aplica.

#### 4.4.8 Rectificación de una verificación inválida

1. El Supervisor del proceso o el verificador original **solicita** la rectificación, con motivo y evidencia.
2. **Decide** un revisor técnico autorizado distinto del verificador original, de quien atendió el ticket y de
   quien propuso su cierre sin intervención. Nunca el Administrador ni el Auditor.
3. Si se autoriza, la verificación original se conserva y se marca como **rectificada**.
4. El ticket vuelve a «pendiente de verificación», sin borrar sus estados ni actuaciones anteriores.
5. Una nueva verificación independiente determina si puede cerrarse de nuevo.

- **Plazo:** sin plazo máximo cuando exista un error acreditado. Es una vía distinta de la reapertura ordinaria de 7
  días del solicitante (§4.2).
- **Límite:** la rectificación de un ticket no es una vía para modificar una orden ya finalizada (§4).
- **Indicadores:** la primera resolución verificada válida es la primera que no haya quedado rectificada; las
  verificaciones anteriores permanecen disponibles para auditoría.
- **Ciclos:** se conservan la identidad y la fecha de cada ciclo de resolución, reapertura y rectificación.
  Modificar `cerrado_at` no basta para reconstruir la historia del ticket.

## 5. Incompatibilidades sobre una misma operación

| Quien… | No puede… |
|---|---|
| prepara un presupuesto | aprobarlo |
| registra un gasto | confirmarlo |
| solicita un pago | autorizarlo |
| autoriza un pago de la orden | conciliar esa orden |
| solicita la recepción, es Supervisor responsable, ejecutó actividades o registró o ejecutó la intervención | dar la conformidad técnica |
| propone el cierre de un ticket sin intervención | verificar ese cierre |
| atendió el ticket o propuso su resolución | verificarla |
| verificó el ticket, lo atendió o propuso su cierre sin intervención | decidir la rectificación de esa verificación |
| tiene rol Administrador | recibir designaciones ni decidir movimientos financieros |

Las incompatibilidades se comprueban sobre la participación registrada en cada acto (autor, solicitante,
presentador, ejecutor), no sobre la función o designación que la persona tenga en ese momento (D5). Una designación
excepcional no exime de ellas.

## 6. Compatibilidad con SIGO existente y brechas

Situación verificada en el código al consolidar este documento:

| Aspecto | Estado actual | Cambio requerido |
|---|---|---|
| Acceso económico del Administrador | `OperacionPolicy::gestionarPresupuesto` lo permite al Administrador. | Retirar el acceso económico implícito en Policies y Actions, conservando sus funciones administrativas. |
| Designaciones | Existe el aprobador técnico designado por área. | Designaciones económicas con ámbito, vigencia, motivo y auditoría; excepcionales entre áreas. |
| Confirmación de gastos | Quien registra el gasto puede confirmarlo. | Confirmación por revisor independiente. |
| Pagos | Borrador → registrado; solo se cancela un borrador; sin reversos. | Paso de autorización independiente; corrección y devolución auditadas. |
| Compromisos | Estados propuesto, activo, liberado y cancelado; no se liberan ni cancelan con gastos confirmados y la liberación deja el saldo en cero. | Estado cumplido, liberación parcial del saldo y representación separada de ejecutado y liberado. |
| Cierre financiero | Solicitud pendiente, desactualizada o retirada; no existe estado «cerrado» (`decidirCierreFinanciero` deniega siempre). | Decisión del conciliador independiente que habilite el cierre; «no aplica» confirmado de forma independiente; reapertura financiera y ajuste poscierre solo tras ratificar su mecanismo (§3.7). |
| Disponibilidad | `DisponibilidadPresupuestaria::comprometido` e `IndicadoresEconomicos` suman `importe_vigente` solo de compromisos en estado activo. Correcto hoy (no existe «cumplido»), pero incorrecto en cuanto se añada. | Importe neto comprometido = original − liberado, también para cumplidos (§3.6.1). |
| Recepción técnica | Quien solicita no decide. | Añadir las incompatibilidades del Supervisor responsable, de quienes ejecutaron actividades y de quien registró o ejecutó la intervención, y la afirmación sobre incidencias. |
| Triage de tickets | `TicketPolicy::gestiona`: clasifican y asignan el Administrador o el Supervisor del área con el proceso asignado. | Retirar al Administrador (§4.4.1). |
| Cierre sin intervención | No existe: un ticket solo se cierra tras atención y verificación. | Propuesta del Supervisor y verificación independiente (§4.4.2). |
| Derivaciones | Una orden correctiva (`ord_corr_ticket_unique`) o un proyecto, excluyentes. | Ninguno; se conserva (§4.4.3). |
| SLA | No existe; `IndicadoresTicket` usa marcas reales. `ReporteTickets` y `TendenciasTickets` muestran «no existe SLA aprobado (D-03)», con referencia errónea (corresponde a D-07). | Límites configurables por prioridad, registro de esperas y ciclos de reapertura (§4.4.4); corregir la referencia en el código. |
| Reapertura | `ReabrirTicketInvalidado`: solo el verificador, cuando la conformidad dejó de estar vigente. | Solicitud de reapertura del solicitante dentro de 7 días (§4.2). |
| Tickets de procesos inactivos | `TicketPolicy::gestiona` y `verificarResolucion` exigen proceso activo: un ticket abierto antes de inactivar no puede verificarse ni cerrarse. | Permitir completar la atención, la verificación y el cierre de tickets anteriores (§4.4.6). |
| Tiempos de resolución y ciclos | `IndicadoresTicket` mide la resolución con la conformidad **vigente** y el cierre con `cerrado_at`, que una reapertura anula. | Primera verificación válida no rectificada y conservación de la identidad y fecha de cada ciclo (§4.4.4, §4.4.8). |
| Rectificación de verificaciones | `ReabrirTicketInvalidado` solo cubre la conformidad invalidada de una orden vinculada; un ticket sin orden no puede rectificarse. | Procedimiento de §4.4.8. |
| Vigencia de límites de SLA | No existe configuración de SLA. | Configuración auditada con vigencia y referencia de cada ticket a los límites aplicables al crearse (§4.4.4). |
| Incidencias en órdenes generales y preventivas | Siempre «no verificable»: no existe relación explícita de tickets, por lo que esas órdenes no pueden finalizarse. | Modelar una relación verificable por tipo de orden (§4.1) antes de exigir el cierre técnico completo. |

La tabla describe el código confirmado (HEAD `4522cbb`). El worktree `feature/sigo-11-d040507` contiene una
implementación sin confirmar de las designaciones económicas y de parte de D-05, **no evaluada**; sus diferencias con
§2.4 se registran en `CIERRE_FUNCIONAL_SIGO_1_1.md` §3.4.

### 6.1 Transición

- Los movimientos y aprobaciones DEMO existentes conservan sus autores y trazabilidad.
- Las reglas nuevas se aplican hacia delante; los registros legítimos anteriores no se invalidan retroactivamente y
  pueden identificarse como registrados con reglas anteriores.
- Los cambios de esquema siguen la estrategia de migraciones de `ARQUITECTURA_SIGO.md`: ampliar, poblar con
  correspondencias revisadas, validar y endurecer después. Su ejecución sobre datos existentes requiere revisión y
  autorización separadas.

## 7. Pendiente de ratificar

- Ratificación formal de las reglas de designaciones D1–D9 y D11 (§2.4), acordadas funcionalmente.
- Designaciones contractuales de D-06 (D10, diferida a B-09).
- Límites monetarios por designación: diferidos (D3) hasta que existan montos institucionales aprobados.
- Evidencias exigidas para cumplido, liberación, corrección y devolución de pagos.
- Tipos de compromiso sin contrato en los que basta la confirmación independiente del gasto.
- Plazo de reapertura de tickets (7 días propuesto) y relación verificable de incidencias para órdenes generales y
  preventivas.
- Mecanismo técnico del ajuste financiero poscierre y de la reapertura financiera (§3.7).
- Límites institucionales de SLA por prioridad (§4.4.4).

## 8. Acuerdos relacionados (a registrar en su decisión)

- **D-02:** el Auditor conserva solo lectura sobre los procesos asignados explícitamente.
- **D-06:** una orden principal por proyecto (como en la implementación actual); la ampliación a varias órdenes se
  diseña aparte.
- **D-12:** recursos bajo custodia del área; los préstamos entre procesos se diseñan aparte para no romper las
  relaciones implementadas.
