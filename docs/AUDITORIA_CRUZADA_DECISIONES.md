# Auditoría documental cruzada de las decisiones D-01 a D-12 (SIGO 1.1)

**Alcance:** `DECISIONES_D01_D02_D09.md`, `DECISIONES_D03_D08.md`, `DECISIONES_D04_D05_D07.md`,
`DECISIONES_D06_D12.md`, `DECISIONES_D10_D11.md` y `REQUERIMIENTOS_SIGO.md` (registro §7, RF y secciones de
módulos). `ARQUITECTURA_SIGO.md` se consulta como referencia porque las Policies citan su matriz.

**Resultado:** solo diagnóstico. No modifica ninguno de los documentos auditados ni el código; cada corrección
documental requiere aprobación y cada implementación, autorización separada.

## 1. Criterios

| Tipo | Definición | Efecto |
|---|---|---|
| **Contradicción (C)** | Dos textos funcionales vigentes establecen reglas incompatibles. | Debe resolverse antes de ratificar o implementar. |
| **Omisión o ambigüedad (A)** | Un punto del registro §7 no tiene regla en su documento, o un término admite varias lecturas. | Completar o precisar el documento. |
| **Brecha técnica (B)** | El código actual difiere de la regla acordada. **No** es una contradicción documental: la regla es correcta y el código está pendiente. | Futura implementación autorizada; no altera la decisión. |

Las secciones de módulos de `REQUERIMIENTOS_SIGO.md` y `ARQUITECTURA_SIGO.md` que describen **permisos
provisionales implementados** se tratan como estado del sistema. Solo cuentan como contradicción cuando contradicen
una decisión ya **confirmada** (D-01 y D-02 para F1.1).

Prioridad: **crítica** (bloquea ratificar o implementar con seguridad), **alta** (afecta a varias decisiones o a la
seguridad), **media** (precisión o trazabilidad).

## 2. Matriz por decisión

| Código | Regla funcional | Módulos | Depende de | Contradicción / omisión | Brecha técnica | Prioridad | Acción propuesta | Ratificación |
|---|---|---|---|---|---|---|---|---|
| D-01 | Área bloqueada con integrantes u órdenes abiertas; proceso y subárea inactivables conservando trabajo; sin nuevas selecciones; cierre de lo existente sin bloqueo circular. | M2, M3, M5, M6, M9 | D-02 | **C-01** (planes) | B-12 | Crítica | Corrección documental de C-01 | F1.1 confirmada; ampliación pendiente |
| D-02 | Alcance común por procesos asignados para todos los módulos; Auditor sin alcance global; órdenes sin proceso fuera del Auditor; designaciones excepcionales limitadas al acto. | M1–M11 | D-04, D-06, D-12 | **C-02** (matrices provisionales), **C-03** (Auditor y economía), A-04 | B-01, B-02 | Crítica | Resolver C-03; anotar C-02 | F1.1 confirmada; ampliación pendiente |
| D-03 | Medidores de uso y condición, catálogo cerrado de unidades, registro y revisión independiente de lecturas. | M3, M6 | D-08, D-10 | A-08 (RF-054), A-11 | B-10 | Media | Precisar trazabilidad | Pendiente |
| D-04 | Tres designaciones económicas de Supervisores; Administrador sin facultades económicas; excepciones entre áreas; sin aprobación automática. | M1, M10 | D-02, D-05 | A-03 (Administrador en M5–M7) | B-03, B-04 | Alta | Extender el principio o acotarlo | Reglas de designaciones acordadas funcionalmente (§8, D1–D11); brechas abiertas |
| D-05 | Flujo de 9 pasos; compromisos cumplido/liberado/cancelado; corrección y devolución de pagos; cierre por conciliador. | M8, M10, M11 | D-04, D-06, D-07 | **A-01** (moneda, impuestos, anticipos, disponible, «no aplica»), A-02 (reapertura) | B-05–B-08 | Crítica | Completar el documento | Pendiente |
| D-06 | Homologación y formalización independientes; adendas versionadas; Administrador fuera de M8. | M8, M10 | D-02, D-04, D-05, D-10 | A-06 (cuenta, documentos externos, ejecución mixta) | B-09 | Media | Completar o diferir expresamente | Pendiente |
| D-07 | Recepción con revisor independiente; incidencias verificables; reapertura de tickets; finalización técnica + financiera. | M5, M7, M8 | D-04, D-05, D-01 | **A-05** (triage, derivaciones, SLA, revisores por tipo) | B-11, B-13 | Alta | Completar el documento | Pendiente |
| D-08 | Tiempo real; uso desde intervención conforme o lectura inicial aprobada; lecturas tardías sin trabajo retroactivo; alertas de condición sin trabajo automático. | M6, M3, M11 | D-03, D-07 | — | B-10 | Media | Ninguna documental | Pendiente |
| D-09 | QR opaco y autenticado; móvil en línea; sin modo sin conexión. | M3, M9 | D-02 | A-07 (TAG manual, cámara denegada) | B-14 | Media | Completar el documento | Pendiente |
| D-10 | JPG/PNG/PDF 10 MB; clasificación individual; versiones inmutables; descargas auditadas; avisos internos tras commit. | Transversal, M5, M7, M8, M10 | D-02, D-05 | **C-03**, A-09 («revisor») | B-15 | Alta | Resolver C-03 | Pendiente |
| D-11 | Indicadores con definición estable; zona `America/Tegucigalpa`; mismo alcance en PDF/XLSX; sin OEE/MTBF. | M11 | D-02, D-05, D-08, D-10 | C-03 (regla 3) | B-16 | Alta | Aplicar resultado de C-03 | Pendiente |
| D-12 | Custodia por área; préstamos entre procesos y áreas con aprobación independiente; Administrador sin facultades operativas; reservas solo Supervisor. | M9, M7 | D-02, D-04, D-06 | A-10 (cuadrillas) | B-01, B-17 | Media | Diferir expresamente | Pendiente |

## 3. Contradicciones

### C-01 — D-01: ¿la inactivación pausa los planes? (crítica)

- **§7 D-01 (confirmada F1.1):** «inactivar conserva relaciones/estados hijos y bloquea nuevas selecciones. No altera
  trabajo anterior **ni pausa planes**».
- **`DECISIONES_D01_D02_D09.md` §1.1:** «Planes preventivos: se detiene la generación mientras alguna referencia
  necesaria esté inactiva».
- **Implementación M6.2 (`EstadoOcurrencia::Bloqueada`):** la ocurrencia queda bloqueada si una referencia deja de
  ser vigente, es decir, ya pausa la generación.
- **Lectura:** la frase de F1.1 se escribió antes de M6 (cuando no había planes ejecutables). La nueva regla y el
  código coinciden; el texto confirmado queda desfasado.
- **Acción:** registrar la ampliación como **modificación expresa** de D-01 (no como simple ampliación), para que el
  asesor ratifique que «pausar la generación» sustituye a «no pausa planes». Sin cambio de código.

### C-02 — D-02: matrices provisionales con Auditor global (alta)

- **§7 D-02 (confirmada F1.1):** «Sin herencia por área/responsabilidad ni alcance global del Auditor».
- **Textos de estado implementado** que mantienen el alcance global: `REQUERIMIENTOS_SIGO.md` (proyectos M8:
  «el Auditor consulta todo con historial»; recursos M9: «Auditor solo lectura global»; presupuestos M10:
  «Consultar: Administrador y Auditor (todas)») y `ARQUITECTURA_SIGO.md` (M5.2: «Auditor mantiene la consulta global
  de operaciones»; matriz de proyectos «Auditor: Todos»).
- **Lectura:** describen fielmente el código, pero lo presentan como permiso vigente sin señalar que contradice una
  decisión confirmada. Es una contradicción documental preexistente.
- **Acción:** anotar en esas secciones que son permisos provisionales superados por `DECISIONES_D01_D02_D09.md`
  §2.2, sin reescribir la descripción histórica. La corrección del código es la brecha B-01.

### C-03 — ¿Consulta el Auditor la información económica de sus procesos? (crítica)

- **`DECISIONES_D10_D11.md` §1.2:** el Auditor consulta «sin acceso económico salvo que se le conceda
  explícitamente»; §2.1 regla 3 menciona la «restricción financiera del Auditor».
- **`DECISIONES_D04_D05_D07.md` §2.1** y **`DECISIONES_D01_D02_D09.md` §2.2:** Auditor de solo lectura limitado a
  procesos asignados, sin excluir la economía.
- **Implementación M10.1–M10.5:** el Auditor consulta y descarga presupuestos, gastos y pagos (`verPresupuesto`).
- **§7 D-02:** «Permisos económicos … pendientes».
- **Lectura:** D-10/D-11 introducen una restricción que no se acordó en D-02 ni en D-04 y que retira un acceso hoy
  implementado. Afecta a pantallas, descargas e informes.
- **Opciones:** (a) el Auditor consulta la economía de sus procesos asignados (coherente con el código y con la
  función de auditoría); (b) solo con concesión explícita. **Recomendación:** (a), con descargas auditadas (D-10
  §1.4), y corregir D-10 §1.2 y D-11 regla 3 para que la restricción financiera se refiera al Operador.

## 4. Omisiones y ambigüedades

| ID | Decisión | Hallazgo | Prioridad | Acción |
|---|---|---|---|---|
| A-01 | D-05 | El registro §7 incluye moneda, compromisos pendientes/acumulados, impuestos/anticipos, anulaciones, definición de «disponible» y cierre «no aplica justificado». El documento consolidado no recoge moneda única sin conversión, importes con impuestos incluidos, anticipos no habilitados, «disponible = autorizado − comprometido vigente» ni quién decide «no aplica». Se trataron en la conversación, pero no quedaron escritos. | Crítica | Añadir una sección a D-05. |
| A-02 | D-05 | §3.5 dice que un cierre confirmado no admite movimientos, y §3.4 admite devoluciones reales de dinero. No se define qué ocurre con una devolución posterior al cierre (¿reapertura?, ¿quién?). | Alta | Definir la reapertura con motivo y el mismo nivel independiente, o prohibirla. |
| A-03 | D-04, D-06, D-12 | El principio «el Administrador administra, no decide» se acordó para M8, M9 y M10. En M5–M7 el Administrador hoy clasifica y asigna tickets (RF-057; `ARQUITECTURA_SIGO.md` M7), asocia tickets a proyectos (M8.5) y gestiona órdenes y planes. No hay regla para esos módulos. | Alta | Decidir si el principio es transversal (recomendado) o exclusivo de M8–M10. |
| A-04 | D-02, D-04 | Se retiró el acceso económico **de gestión** del Administrador, pero no se dijo si conserva la **consulta** económica. | Media | Precisar (recomendado: consulta sí, gestión no). |
| A-05 | D-07 | El registro §7 incluye triage, derivaciones múltiples, SLA y revisores por tipo de trabajo. El documento solo cubre conformidad, incidencias y reapertura. | Alta | Completar D-07 o diferir esos puntos expresamente. |
| A-06 | D-06 | El registro incluye «cuenta», documentos externos mínimos y ejecución mixta por hito; el documento no los trata. | Media | Completar o diferir expresamente. |
| A-07 | D-09 | RF-108 exige una alternativa manual (TAG) y el manejo de la cámara denegada; el documento no los recoge. | Media | Añadir a D-09 §4.1. |
| A-08 | D-03 | RF-054 (lecturas) está trazado a M6; `DECISIONES_D03_D08.md` sitúa medidores y lecturas en M3. RF-054 incluye además la «duración de indisponibilidad», que ningún documento trata. | Media | Ajustar la trazabilidad de RF-054 y decidir la indisponibilidad. |
| A-09 | D-10 | «Revisor» designa tres funciones distintas: revisor económico (D-04), revisor técnico (D-07) y revisor de lecturas (D-03). D-10 §1.5 los mezcla en «revisor (gastos y lecturas por revisar)». | Media | Usar nombres distintos en los destinatarios de avisos. |
| A-10 | D-12 | El registro menciona «kits/cuadrillas»; el documento excluye los kits pero no menciona las cuadrillas. | Media | Diferir expresamente. |
| A-11 | D-03 | El registro D-03 trata también herencia de subárea, trabajo libre y tipos de gestión (F1.4, pendiente de validación). El documento de D-03 solo cubre medidores, sin indicar que esos puntos siguen en su estado anterior. | Media | Añadir una nota de alcance. |
| A-12 | — | `ARQUITECTURA_SIGO.md` (resumen de pendientes) atribuye el «SLA de tickets» a D-03; según §7 pertenece a D-07. Error preexistente. | Media | Corregir la referencia. |

## 5. Brechas técnicas (no alteran las decisiones)

| ID | Regla | Estado del código | Decisión |
|---|---|---|---|
| B-01 | Auditor por procesos asignados | Acceso global en `OperacionPolicy`, `ActividadPolicy`, `ProyectoPolicy`, `RecursoPolicy`, `AreaPolicy` y sus scopes. | D-02 |
| B-02 | Designaciones excepcionales limitadas al acto | No existen. | D-02, D-04 |
| B-03 | Administrador sin gestión económica | `OperacionPolicy::gestionarPresupuesto` lo permite. | D-04 |
| B-04 | Designaciones económicas | Solo existe el aprobador técnico por área. | D-04 |
| B-05 | Gasto confirmado por revisor independiente | Quien registra puede confirmar. | D-05 |
| B-06 | Pago con autorización independiente; corrección y devolución | Borrador → registrado, sin autorización ni reversos. | D-05 |
| B-07 | Compromiso cumplido y liberación parcial | No se libera con gastos confirmados; la liberación deja saldo cero. | D-05 |
| B-08 | Cierre financiero decidido por conciliador | `decidirCierreFinanciero` deniega siempre (RF-086 no habilitado). | D-05 |
| B-09 | Homologación y formalización independientes; Administrador fuera de M8 | `ProveedorPolicy` (solo Administrador), `ContratoPolicy`/`GestionContratos`, `GarantiaContratoPolicy`. | D-06 |
| B-10 | Medidores, lecturas, programación por uso, alertas | No existen; solo se programan planes por tiempo. | D-03, D-08 |
| B-11 | Revisor técnico sin ser Supervisor responsable ni ejecutor | Solo se impide a quien solicitó. | D-07 |
| B-12 | Inactivación sin nuevas selecciones ni bloqueo circular | Comprobación parcial (activos); falta verificar todas las altas y cierres. | D-01 |
| B-13 | Incidencias verificables en órdenes generales y preventivas | Siempre «no verificable». | D-07 |
| B-14 | QR opaco y autenticado | No existe. | D-09 |
| B-15 | Versionado, clasificación individual y descargas auditadas | No existen; avisos sin destinatarios por designación. | D-10 |
| B-16 | Indicadores con definición estable | Panel e indicadores parciales. | D-11 |
| B-17 | Préstamos entre procesos y áreas; Administrador sin facultades operativas en M9 | `CrearReserva` no compara procesos; `RecursoPolicy::gestiona` global para el Administrador. | D-12 |

## 6. Dependencias para implementar

1. **D-02 (B-01)** primero: corrige un acceso contrario a una decisión confirmada y es prerrequisito de cualquier
   informe de D-11.
2. **Modelo de designaciones (D-04)**: lo necesitan D-05, D-06, D-07, D-12 y las excepciones de D-02.
3. **D-05** después de D-04; **D-07** después de D-05 (la finalización exige el cierre financiero).
4. **D-06** y **D-12** sobre el modelo de designaciones.
5. **D-03/D-08**, después **D-10** (avisos y documentos) y **D-11** al final (depende de todas).
6. **D-01** y **D-09** son independientes y pueden intercalarse.

## 7. Correcciones documentales propuestas (no aplicadas)

| Orden | Corrección | Documento |
|---|---|---|
| 1 | Resolver C-03 y ajustar D-10 §1.2 y D-11 regla 3. | `DECISIONES_D10_D11.md` |
| 2 | Añadir A-01 y A-02 a D-05. | `DECISIONES_D04_D05_D07.md` |
| 3 | Registrar C-01 como modificación expresa de D-01. | `DECISIONES_D01_D02_D09.md` |
| 4 | Decidir A-03 (Administrador en M5–M7) y A-04. | Documentos de D-02 y D-04 |
| 5 | Completar o diferir A-05 (D-07), A-06 (D-06), A-07 (D-09), A-10 (D-12). | Documentos respectivos |
| 6 | Anotar C-02 en las matrices provisionales. | `REQUERIMIENTOS_SIGO.md`, `ARQUITECTURA_SIGO.md` |
| 7 | Precisiones A-08, A-09, A-11, A-12. | Documentos respectivos |

## 8. Resoluciones aplicadas

Las secciones 2 a 7 conservan el diagnóstico inicial. Esta tabla registra cómo quedó cada hallazgo tras las
decisiones del usuario. Todas las resoluciones siguen **acordadas funcionalmente, pendientes de ratificación
formal**. Las brechas técnicas B-01 a B-17 no se convirtieron en cambios de decisiones.

| ID | Resolución | Estado | Documento actualizado |
|---|---|---|---|
| C-01 | La regla «no pausa planes» se sustituye por «se detiene la generación mientras existan referencias inactivas». Registrada como modificación expresa de una decisión confirmada. | Requiere nueva ratificación | `DECISIONES_D01_D02_D09.md` §1.1, §1.3 |
| C-02 | Identificada como comportamiento provisional superado por D-02, sin borrar las descripciones históricas. | Registrada; la anotación en `REQUERIMIENTOS_SIGO.md` y `ARQUITECTURA_SIGO.md` está pendiente de autorizar | `DECISIONES_D01_D02_D09.md` §5 |
| C-03 | El Auditor consulta la economía de sus procesos asignados en solo lectura, con descargas registradas y sin alcance global; la restricción financiera se aplica al Operador. | Resuelta | `DECISIONES_D10_D11.md` §1.2, §2.1; `DECISIONES_D01_D02_D09.md` §2.2 |
| A-01 | Moneda, impuestos, anticipos, disponible (importe neto comprometido = original − liberado, también para cumplidos), gasto, pagos parciales y «no aplica» con confirmación independiente. | Resuelta | `DECISIONES_D04_D05_D07.md` §3.6 |
| A-02 | Reapertura financiera antes de finalizar la orden; ajuste poscierre vinculado si ya está finalizada. El mecanismo técnico queda pendiente. | Regla resuelta; mecanismo pendiente | `DECISIONES_D04_D05_D07.md` §3.7 |
| A-03 | Principio del Administrador transversal a M1–M11, con tabla por módulo. | Resuelta | `DECISIONES_D01_D02_D09.md` §2.4; `DECISIONES_D04_D05_D07.md` §1 |
| A-04 | Política restrictiva: el Administrador administra usuarios, estructura y designaciones y ve estados y recuentos financieros sin datos sensibles; no consulta importes ni detalle, no descarga documentos económicos, no ve datos bancarios ni exporta economía; bitácora con campos económicos ocultos; sin facultad de supervisión económica global en 1.1. | Resuelta funcionalmente | `DECISIONES_D01_D02_D09.md` §2.4, §2.5, §5 |
| A-05 | Triage por el Supervisor del proceso (sin Administrador); cierre sin intervención con verificación independiente; una derivación principal por ticket; SLA 24/7 configurable, sin pausas y con ciclos de reapertura; reapertura por solicitante (7 días) y verificador; un único modelo de revisor técnico con incompatibilidades ampliadas; tickets de procesos inactivos completables. | Resuelta funcionalmente; quedan los límites de SLA, la definición de «primera atención efectiva» y la rectificación de verificaciones inválidas | `DECISIONES_D04_D05_D07.md` §4.2, §4.4, §5, §6 |
| A-06 | «Cuenta» corregida: es la cuenta de acceso (RF-105), no una cuenta bancaria; los proveedores no tienen cuentas, sin portal ni quinto rol. Ejecución mixta: se conserva lo implementado en M8.3 (`ModalidadProyecto`, `AsignacionEjecutor`, RN-12). | Resuelta funcionalmente; sigue pendiente la definición de documentos externos mínimos | `DECISIONES_D06_D12.md` §2.4, §2.5, §8 |
| A-07 | Alternativa manual (TAG) y cámara denegada incorporadas desde RF-108. | Resuelta | `DECISIONES_D01_D02_D09.md` §4.1 |
| A-08 | Trazabilidad de RF-019/RF-054 aclarada. Períodos de indisponibilidad por activo como única fuente oficial nueva (instante real y de registro, causa, programada/no programada, sin solapamientos, concurrencia controlada, correcciones auditadas); estado técnico sin automatismos; permisos por rol; avería sin orden mediante ticket e inicio retrospectivo justificado; `indisponibilidad_minutos` como dato legado sin conversión. | Resuelta funcionalmente; quedan las causas admitidas y las evidencias de inicios retrospectivos | `DECISIONES_D03_D08.md` §2.5, §4 |
| A-09 | Destinatarios de avisos con nombres distintos para cada revisor. | Resuelta | `DECISIONES_D10_D11.md` §1.5 |
| A-10 | Cuadrillas y kits fuera de SIGO 1.1; las actividades siguen asignándose a distintos responsables con las funciones existentes. | Diferida expresamente | `DECISIONES_D06_D12.md` §3.2, §8 |
| A-11 | Nota de alcance: los puntos F1.4 de D-03 siguen en su estado anterior. | Resuelta | `DECISIONES_D03_D08.md` |
| A-12 | Referencia «SLA de tickets D-03» corregida a D-07. Persiste la misma referencia errónea en textos visibles de `ReporteTickets` y `TendenciasTickets` (código, no modificado). | Resuelta en documentación; corrección de código pendiente | `ARQUITECTURA_SIGO.md` |
| C-02 (aplicación) | Anotadas como provisionales y contrarias a D-02 las seis descripciones de alcance global del Auditor, sin borrar el texto histórico. | Resuelta en documentación | `REQUERIMIENTOS_SIGO.md` (M8, M9, M10); `ARQUITECTURA_SIGO.md` (M5.2, matriz de proyectos, M9) |

Nuevas brechas técnicas identificadas al cerrar A-05 (no alteran las decisiones):

| ID | Regla | Estado del código | Decisión |
|---|---|---|---|
| B-18 | Tickets anteriores a la inactivación completables | `TicketPolicy::gestiona` y `verificarResolucion` exigen proceso activo. | D-01, D-07 |
| B-19 | Reapertura por el solicitante dentro de 7 días | Solo reabre el verificador (`ReabrirTicketInvalidado`). | D-07 |
| B-20 | Cierre sin intervención con verificación independiente | No existe. | D-07 |
| B-21 | SLA configurable, esperas y ciclos de reapertura | No existe; textos visibles citan D-03. | D-07, D-11 |
| B-22 | Triage sin Administrador | `TicketPolicy::gestiona` incluye al Administrador. | D-07, A-03 |
| B-23 | Administrador sin detalle económico | `Rol.php` le concede `presupuestos.consultar` y `presupuestos.gestionar`; `PanelOperativo` le muestra la sección económica con importes; descargas y exportaciones al mismo alcance. | D-02, A-04 |
| B-24 | Bitácora con campos económicos ocultos para el Administrador | Los eventos económicos se muestran íntegros a quien consulta la bitácora. | D-02, A-04 |
| B-25 | Períodos de indisponibilidad por activo | No existen; solo `estado_tecnico` actual e `indisponibilidad_minutos` manual en M6.3. | D-03, A-08 |
| B-26 | Intervenciones vinculadas al período, sin tiempo manual adicional | `GuardarIntervencion` admite `indisponibilidad_minutos` libre. | D-03, A-08 |
| B-27 | Primera verificación válida y conservación de ciclos | `IndicadoresTicket` mide la resolución con la conformidad vigente y el cierre con `cerrado_at`, que una reapertura anula; no reconstruye los ciclos. **Brecha de implementación, no contradicción funcional.** | D-07, D-11 |
| B-28 | Rectificación de verificaciones de tickets sin orden | `ReabrirTicketInvalidado` solo cubre la conformidad invalidada de una orden vinculada. | D-07 |
| B-29 | Vigencia de los límites de SLA por ticket | No existe configuración de SLA ni referencia de cada ticket a sus límites. | D-07 |
| B-30 | Administrador sin facultades operativas en M5 y M6 | `OperacionPolicy` y `ActividadPolicy` (`gestiona`) le permiten crear, editar, cancelar y solicitar autorización y recepción de órdenes, y gestionar actividades; `PlanMantenimientoPolicy::gestionaProceso` le permite gestionar planes y omitir ocurrencias. No decide autorizaciones, recepciones ni cierre financiero, ni registra intervenciones. Alta, elevable a crítica si permitiera eludir esos controles. | D-02, D-04, A-03 |
| B-31 | Proveedor con tipo explícito: persona individual o empresa | La tabla `proveedores` no tiene tipo; RF-105 queda parcial. | D-06 |

B-30 y B-31 se añadieron en la revisión de coherencia del 2026-11-29 (`CIERRE_FUNCIONAL_SIGO_1_1.md` §3.3, §9–§11),
sin modificar los identificadores anteriores.

Decisiones de D-07 y D-11 cerradas en esta revisión (acordadas funcionalmente, pendientes de ratificación formal):

| Tema | Decisión | Condiciones | Documento |
|---|---|---|---|
| Primera atención efectiva | Primera transición de «asignado» a «en atención» por el Operador responsable (`IniciarAtencionTicket`); sin actuación adicional. | Clasificación y asignación no cuentan; la reapertura no reemplaza la marca; cierres sin intervención fuera del indicador. | `DECISIONES_D04_D05_D07.md` §4.4.7 |
| Rectificación de verificación inválida | Solicitan el Supervisor del proceso o el verificador original; decide un revisor técnico independiente. | Sin plazo máximo con error acreditado; verificación original conservada como rectificada; no modifica órdenes finalizadas; la primera resolución válida es la primera no rectificada. | `DECISIONES_D04_D05_D07.md` §4.4.8 |
| Límites de SLA | Límites vigentes al crear el ticket. | Configuración técnica del Administrador, auditada y con vigencia; sin valores ficticios; sin asignación retroactiva. | `DECISIONES_D04_D05_D07.md` §4.4.4 |
| Plan de validación D-11 | Documentado ahora; pruebas después de integrar el trabajo en curso. | Etapa 1 (código existente) y etapa 2 (con cada implementación); SQLite en memoria y después Percona aislado; sin pruebas destinadas a fallar. | `DECISIONES_D10_D11.md` §2.3 |

Decisiones de designaciones (B-02, B-03, B-04) cerradas el 2026-11-29 (acordadas funcionalmente, pendientes de
ratificación formal). Son **decisiones**: las brechas B-02, B-03 y B-04 siguen abiertas hasta evaluar su
implementación.

| ID | Decisión | Condiciones | Documento |
|---|---|---|---|
| D1 | Modelo propio `designaciones_economicas`; `aprobadores_area` sin cambios. | — | `DECISIONES_D04_D05_D07.md` §2.4 |
| D2 | La aprobación presupuestaria corresponde al aprobador económico. | La autorización técnica sigue separada. | §2.4 |
| D3 | Sin límites monetarios en 1.1. | Ni como estructura opcional sin uso. | §2.4 |
| D4 | Excepciones por acto identificable. | Acto pendiente existente; no se transfiere a sustitutos; se agota al decidirse; lectura solo del expediente de esa operación; sin listados ni `proceso_usuario`. | §2.4.1 |
| D5 | Incompatibilidades por participación real registrada. | Persisten aunque cambie la función o la designación. | §2.4, §5 |
| D6 | Sin persona independiente, la decisión queda pendiente. | Motivo visible; aviso al Administrador sin datos económicos sensibles. | §2.4.4 |
| D7 | Sin designaciones automáticas. | Prepararlas antes del despliegue; registros anteriores válidos. | §2.4 |
| D8 | Auditor con lectura económica de sus procesos asignados. | Con permiso de consulta y solo lectura. Cierra C-03. | §2.4 |
| D9 | Lectura del Supervisor responsable sin designación. | Solo el de `supervisor_id`, activo y con el proceso asignado; presupuesto, partidas, versiones, estados, aprobaciones, historial y totales; sin gastos y pagos individuales, datos bancarios ni contratos; sin gestión ni aprobación. | §2.4.2 |
| D10 | **Diferida** a B-09. | Designaciones contractuales de D-06. | §2.4 |
| D11 | Historial íntegro y revocación explícita. | Seis causas; sin reactivación automática. | §2.4.3 |

Con estas decisiones, B-02 deja de figurar «sin diseño técnico definido»: su regla funcional está definida, aunque
falta el diseño de detalle de la referencia al acto.

## 9. Aviso para la implementación en curso de D-05

La implementación aislada de D-04/D-05/D-07 debe conocer antes de cerrar su entrega:

1. **Disponibilidad (§3.6.1 de D-05).** Hoy `DisponibilidadPresupuestaria::comprometido` e `IndicadoresEconomicos`
   suman `importe_vigente` solo de compromisos activos. Al introducir «cumplido», el importe neto comprometido debe
   ser original − liberado, también para los cumplidos; de lo contrario, cumplir un compromiso liberaría por error
   lo ejecutado.
2. **«No aplica» (§3.6).** Lo prepara el gestor y lo confirma un conciliador independiente; la ausencia de
   registros no basta.
3. **Poscierre (§3.7).** La regla funcional está definida, pero el mecanismo de reapertura financiera y de ajuste
   poscierre **no está ratificado**: no debe inventarse ni implementarse.
4. **Auditor (C-03).** Conserva la consulta económica de lectura dentro de sus procesos asignados; no debe retirarse
   al restringir el alcance global.
5. **Administrador (A-03).** No prepara, aprueba, confirma ni cierra movimientos económicos; su consulta económica
   (A-04) sigue pendiente.

## 10. Parámetros todavía sin definir

| Decisión | Parámetro |
|---|---|
| D-07 | Valores oficiales de los límites de SLA por prioridad (la regla de vigencia, la primera atención y la rectificación ya están decididas). |
| D-06 | Documentos externos mínimos por tipo de proveedor (cuenta de acceso y ejecución mixta ya resueltas). |
| D-12 | Ninguno para 1.1: préstamos decididos (§3.1 de D-06/D-12); cuadrillas y kits diferidos. |
| D-11 | Validación de fórmulas e indicadores contra datos reales. |
| D-03 | Causas admitidas de indisponibilidad y evidencias de inicios retrospectivos. |
| D-04 | Montos institucionales de los límites monetarios (diferidos por D3) y diseño de las designaciones contractuales (D10, con B-09). Las reglas D1–D9 y D11 ya están acordadas. |
