# Brechas B-05 a B-08 (SIGO 1.1, Fase 6)

Rama `feature/sigo-11-fase6-integracion`, worktree `SIGO-fase6`, sin commit. Base funcional: `docs/DECISIONES_D04_D05_D07.md` (D-04 y D-05), con la decisión D4 `decidirSolicitudPresupuestaria` aprobada funcionalmente por el usuario el 2026-11-30 y pendiente de las certificaciones técnicas. Las pruebas usan SQLite en memoria. Ninguna migración se ha aplicado sobre datos existentes.

## 1. Estado por brecha

| Brecha | Estado | Base |
|---|---|---|
| B-05 Gastos | Implementada y probada. Ajuste: quien adjunta comprobantes también participa. | D-05 §5; `GestionGastos`, `SeparacionGastosD05Test`, `GastosM103Test`, `CierreFinancieroB08Test` |
| B-06 Pagos | Solicitud y autorización independiente implementadas y probadas. Ajuste: no autoriza quien editó el borrador. Corrección, devolución y reversión **pendientes de diseño**. | D-05 §3.4, §5 y §7; `TramitarSolicitudPago`, `AutorizacionPagosD05Test`, `PagosM104Test` |
| B-07 Compromisos | Parcial. Regla de disponibilidad (§3.6.1) implementada y probada; la ficha de contrato suma ahora el comprometido neto (activos + cumplidos). Paso a «cumplido» y liberación parcial con gastos confirmados **pendientes de decisión funcional**. | D-05 §3.2, §3.3, §3.6.1 y §7 |
| B-08 Conciliación y cierre | Parcial. Confirmación del cierre por un conciliador independiente, «no aplica» justificado, bloqueo poscierre y requisito financiero de M5 implementados y probados. Reapertura, ajustes poscierre, órdenes con contrato y rechazo o devolución por el conciliador **pendientes de diseño**. | D-05 §3.5, §3.6, §3.7 y §5 |

## 2. Cambios realizados

### B-05
- `GestionGastos::participantesGasto` (ahora pública) suma a los autores de `comprobantes_gasto.registrado_por_id`, además del creador, el último editor y los editores registrados en la bitácora. Quien adjuntó el respaldo no confirma el gasto.
- `GastoController::show` usa la misma participación para no ofrecer el botón «Confirmar» a quien la Action rechazaría.

### B-06
- `TramitarSolicitudPago::participantesPago`: creador, último editor y editores registrados en la bitácora (`pago.creado`, `pago.borrador_actualizado`). `autorizar` los excluye junto con el solicitante, y el aviso D6 los descarta como destinatarios.
- `PagoController::show` aplica la misma exclusión a `puedeAutorizar`.

### B-07
- `ContratoController::show`: el total comprometido del contrato suma los compromisos activos y cumplidos. Pasar a «cumplido» no libera lo ejecutado. La etiqueta visible se conserva («Comprometido activo»).

### B-08
- Migración `2028_02_01_000001_habilitar_cierre_financiero_b08.php` (ampliación compatible, sin modificar filas existentes):
  - columnas `justificacion_no_aplica`, `confirmado_por_id`, `confirmado_at`, `token_decision` (única), `huella_decision` y `cerrada_operacion_id` (única: un cierre confirmado por orden);
  - sustituye los triggers y el CHECK de M10.5 por su versión ampliada: el estado `confirmado` exige la decisión completa; los demás estados no pueden llevarla;
  - una solicitud nace sobre una fotografía «conciliado» sin justificación, o sobre una «no aplica» con justificación;
  - el registro es inmutable fuera del estado pendiente, incluida la justificación;
  - recrea el trigger de no borrado, porque SQLite reconstruye la tabla al añadir la clave foránea;
  - `down()` se niega si hay cierres confirmados o solicitudes «no aplica».
- `EstadoCierreFinanciero::Confirmado`. `CierreFinanciero` añade la relación `confirmadoPor` y el método `esNoAplica()`.
- `OperacionPolicy::decidirCierreFinanciero`: solo para quien tiene una designación ordinaria vigente de conciliador. No hay excepción D4 para este acto, y el Administrador y el aprobador técnico no lo obtienen por su rol.
- `GestionCierreFinanciero::confirmar`. Bloquea la orden y la solicitud y revalida, en este orden:
  - la solicitud está pendiente y la orden no tiene ya un cierre confirmado;
  - la huella vista coincide con la de la solicitud;
  - el actor no es el solicitante;
  - el actor no autorizó ningún pago de la orden;
  - la designación de conciliador sigue vigente;
  - la huella recalculada coincide con la de la solicitud;
  - el resultado sigue siendo «conciliado», o «no aplica» con justificación y cierre técnico;
  - no hay ninguna solicitud presupuestaria pendiente.

  El reenvío con el mismo token es idempotente. Registra `cierre_financiero.confirmado` en la auditoría.
- «No aplica» (§3.6): `solicitar` exige una justificación del gestor y que la comprobación técnica sea «Correcto». El aviso D6 se emite si no queda ningún conciliador independiente elegible (`DestinatariosAviso::conciliadoresCierre`).
- Cierre confirmado:
  - `BloquearPresupuesto::orden` rechaza cualquier escritura económica posterior;
  - `DecidirAutorizacion` no decide versiones presupuestarias;
  - la evaluación de la conciliación sigue disponible, porque es solo una fotografía de lectura.
- `ControlFinancieroCierre` sustituye a `FinanzasNoDisponibles`. El requisito M10 de la finalización M5 queda:
  - «Cumplido» solo si hay un cierre confirmado cuya huella coincide con la conciliación actual;
  - «Pendiente» en cualquier otro caso. Antes era «no verificable».
- Interfaz:
  - formulario de confirmación, que solo se ofrece a un conciliador compatible;
  - aviso para el conciliador incompatible;
  - campo de justificación del «no aplica»;
  - banner y fila de historial del cierre confirmado.

  El informe económico muestra «Cierre financiero … confirmado».
- La comprobación informativa `autorizacion` pasa de «Bloqueado» a «Pendiente» y cambia su texto. Esto altera la huella: cualquier solicitud pendiente previa queda desactualizada en la siguiente evaluación, sin perder su historia.

## 3. Acuerdos funcionales (2026-11-30, pendientes de ratificación formal)

1. A-1: la justificación del «no aplica» es obligatoria, no puede quedar vacía tras eliminar espacios y admite hasta 2,000 caracteres, **sin mínimo de 20**. Aprobado e implementado en la primera ronda (§5).
2. A-2: el «no aplica» requiere cierre técnico previo. Coincide con el código.
3. A-3: quien confirmó gastos puede confirmar el cierre si tiene designación de conciliador, no solicitó el cierre, no autorizó pagos de la orden y cumple las demás incompatibilidades. Coincide con el código.
4. A-4: una solicitud presupuestaria pendiente bloquea la confirmación. Coincide con el código.

El diseño de los pendientes está en `docs/DISENO_PENDIENTES_B06_B08.md`.

## 4. Pendiente por falta de diseño funcional (no implementado)

- **Pagos:** corrección, anulación de un pago registrado, devolución, reintegro y reversión financiera (D-05 §3.4 y §7). Solo existe la cancelación de borradores.
- **Compromisos:**
  - transición a «cumplido», que requiere definir quién la decide y con qué evidencia, la conformidad contractual de §3.3, y qué tipos sin contrato pueden basarse en la confirmación del gasto;
  - liberación o reducción parcial cuando hay gastos confirmados;
  - liberación o reducción de compromisos contractuales, que siguen bloqueadas.
- **Cierre:**
  - reapertura financiera y ajustes posteriores al cierre (§3.7);
  - ~~rechazo o devolución por el conciliador~~: devolución implementada (D-19, §5); no existe rechazo definitivo;
  - cierre de órdenes con contrato, cuya conciliación sigue «Bloqueado: pendiente de resolución contractual» y no puede cerrarse hasta definir la verificación contractual;
  - cierre de órdenes canceladas.

## 5. Primera ronda de programación (A-1, D-08, D-14, D-19)

Autorizada el 2026-11-30. Diseño de referencia: `docs/DISENO_PENDIENTES_B06_B08.md` §8. Migraciones nuevas o ampliadas **no aplicadas** a bases persistentes.

### A-1

- `GestionCierreFinanciero::solicitar`: la justificación del «no aplica» se recorta; vacía equivale a ausente; máximo 2,000; sin mínimo. Un texto «0» ya no se confunde con vacío.
- Vista de conciliación: sin `minlength="20"`.

### D-08: anulación de un gasto confirmado

- Tabla `solicitudes_anulacion_gasto` (migración `2028_02_02_000001`): solicitada → autorizada | retirada; una abierta por gasto (`abierta_gasto_id` única); contenido inmutable; sin borrado; CHECK de que quien autoriza no es quien solicitó.
- `GestionGastos::solicitarAnulacion` (gestor; motivo de 5 a 2,000; gasto confirmado sin pagos registrados), `autorizarAnulacion` (habilidad `autorizarAnulacionGasto`: designación ordinaria de **Conciliador**; excluye al solicitante y a quienes registraron, editaron o adjuntaron comprobantes; revalida pagos y huella) y `retirarAnulacion` (gestor). La anulación ocurre solo al autorizar, con el motivo de la solicitud y quien autoriza como actor.
- El gasto no cambia mientras la solicitud está abierta. Aviso D6 si no hay revisor elegible.
- Auditoría: `gasto.anulacion_solicitada`, `gasto.anulacion_retirada` y `gasto.anulado` (sin texto libre).
- Rutas: `gastos/{gasto}/anular` pasa a ser la solicitud; nuevas `anulaciones/{solicitud}/autorizar` y `/retirar`. Ficha del gasto con bloque pendiente, autorización, retiro e historial.

### D-14: liberación o cancelación de compromisos

- Tabla `solicitudes_cierre_compromiso` con las mismas reglas y `tipo` (liberacion | cancelacion).
- `GestionCierreCompromiso::solicitar` (gestor; reglas de estado, contrato y gastos confirmados al solicitar), `autorizar` (habilidad `autorizarCierreCompromiso`: designación ordinaria de **Aprobador**; excluye al solicitante; la huella fija estado, saldo vigente, contrato, tipo y motivo, y se rechaza si el compromiso cambió) y `retirar`.
- `CerrarCompromiso` queda como núcleo interno sin entrada directa.
- Excepción conservada: la cancelación derivada de los compromisos **propuestos** al cancelar la orden sigue siendo directa; una solicitud abierta de ese compromiso queda retirada con constancia en la misma transacción.
- Auditoría: `compromiso.cierre_solicitado`, `compromiso.cierre_autorizado`, `compromiso.cierre_retirado`, además del movimiento de liberación o cancelación.
- Panel de presupuesto: bloque pendiente, retiro y formulario de autorización.

### D-19: devolución de la solicitud de cierre

- Estado `devuelto` en `cierres_financieros` (columnas `devuelto_por_id`, `devuelto_at`, `motivo_devolucion`, `token_devolucion`; migración B-08 ampliada; CHECK con datos completos y devolvedor distinto del solicitante).
- `GestionCierreFinanciero::devolver`: conciliador designado con las mismas incompatibilidades que la confirmación; motivo obligatorio (recortado, hasta 2,000); idempotente; terminal y sin rechazo definitivo: el gestor puede presentar una solicitud nueva. Sin efecto económico.
- Auditoría `cierre_financiero.devuelto` sin el motivo. Formulario en la conciliación e historial con el motivo.

### Regla derivada en el cierre

`confirmar` también se rechaza si la orden tiene una solicitud de anulación de gasto o de liberación o cancelación de compromiso abierta (analogía con A-4).

### Decisiones derivadas pendientes de ratificación

1. D-08: revisor = designación de **Conciliador**; no hay denegación por el revisor, solo retiro por el gestor. La exclusión de quien confirmó el gasto es la decisión aprobada D-08-bis (ver «Revisión previa a B-09»).
2. D-14: autorizador = designación de **Aprobador**; la cancelación derivada de propuestos al cancelar la orden sigue directa. La reducción quedó cubierta en la revisión previa a B-09.
3. Solicitudes abiertas bloquean la confirmación del cierre financiero.
4. D-19: la devolución exige las mismas incompatibilidades que la confirmación (solicitante y autorizadores de pagos).
5. Un token ya usado en un movimiento del gasto no sirve para solicitar ni autorizar una anulación.

### Revisión previa a B-09 (2026-11-30)

**D-08-bis: quien confirmó el gasto (aprobada el 2026-11-30, pendiente de ratificación formal).**
- Antes de la decisión, quien confirmó un gasto podía autorizar después su anulación: revisaba su propia confirmación.
- Regla aprobada: el confirmador original queda excluido.
- Implementación:
  - `GestionGastos::incompatiblesAnulacion` (participantes del expediente más `confirmado_por_id`) se aplica en la revalidación transaccional de `autorizarAnulacion`, en los destinatarios del aviso D6 al solicitar y en la bandera `puedeAutorizarAnulacion` de la ficha, que muestra el aviso de revisor incompatible.
  - La Policy `autorizarAnulacionGasto` sigue siendo de nivel orden (designación de Conciliador); la incompatibilidad depende del gasto concreto y la revalida la Action con filas bloqueadas, por lo que una llamada directa no la elude.
- Pruebas (`AutorizacionesIndependientesD08D14Test`):
  - el confirmador no autoriza y un conciliador independiente sí;
  - el confirmador no figura entre los decisores del aviso D6;
  - sin conciliador elegible, la solicitud queda pendiente y se avisa al Administrador;
  - la llamada directa a la Action se rechaza.
- Los ayudantes de prueba autorizan ahora con una revisora independiente, porque Sofía confirma los gastos del escenario.
**D-14: reducción del compromiso (bypass corregido).**
- `AjustarCompromiso` permitía al gestor reducir solo un compromiso activo sin gastos hasta 0.01. El efecto era el de una liberación (vigente ↓, disponible ↑) sin la autorización independiente que D-14 exige para «toda liberación».
- Corrección:
  - la reducción no tiene entrada directa: `ejecutar` la rechaza;
  - la ruta `ajustar` con tipo «reduccion» registra una solicitud en `solicitudes_cierre_compromiso` (tipo `reduccion`, columna `importe` obligatoria solo en ese tipo e inmutable; CHECK en la migración no aplicada);
  - autoriza un Aprobador independiente, que aplica `AjustarCompromiso::reducir` con las mismas reglas: activo, sin contrato, sin gastos confirmados, menor que el vigente;
  - huella con el importe;
  - el incremento sigue siendo directo, porque consume disponibilidad.
- No se implementa D-13 (liberación parcial con gastos confirmados), que sigue bloqueada.
- Otras vías revisadas, sin bypass:
  - alta: solo crea en «propuesto»;
  - activación: consume disponibilidad;
  - vínculo con contrato: no cambia el vigente;
  - «cumplido»: sin transición implementada;
  - cancelación de la orden: solo propuestos.

**Cancelación derivada de propuestos.** Se conserva. Es segura porque:
- `verificarCancelacion` rechaza la cancelación de la orden si hay pagos registrados, gastos confirmados o compromisos activos o cumplidos;
- los propuestos no reservan disponibilidad;
- cada cancelación deja movimiento y auditoría (`compromiso.cancelado`), y la solicitud abierta queda retirada con `compromiso.cierre_retirado`.

### Comprobaciones

Todas en SQLite `:memory:`, con `C:\php84\php.exe`, desde una copia aislada con `vendor`.

- Pruebas nuevas:
  - `AutorizacionesIndependientesD08D14Test` (12 pruebas): roles, independencia, idempotencia, retiro, operaciones no permitidas, IDs ajenos, llamadas directas, triggers y CHECK, negativa de `down()`, cancelación de la orden y bloqueo del cierre.
  - `CierreFinancieroB08Test`: tres pruebas D-19 y A-1 ajustado.
- Pruebas existentes adaptadas al flujo de dos pasos, mediante ayudantes en `ContextoCompromisos`: anulación y cierre de compromisos, eventos de auditoría nuevos, actor del cierre (quien autoriza) y lista de migraciones de E2.2.
- Suites Presupuestos, Dashboard, Reportes, Notificaciones, Recursos, Ordenes, Operaciones, Proyectos, Concurrencia y Certificacion: 1100 pruebas, 1098 correctas. Los dos fallos eran índices de eventos de auditoría desplazados por los eventos nuevos; tras corregirlos, `GastosIntegridadM103Test` y `CompromisosM102Test` pasan (49 pruebas). No se repitió la ejecución conjunta completa ni la regresión general.
- `php -l`, Pint `--test` de los archivos PHP cambiados y `git diff --check`: sin observaciones.
- Las vistas Blade se verificaron solo al renderizarse en las pruebas Feature.
- Sin pruebas de navegador ni Percona.
- Tras la revisión previa a B-09:
  - 2 pruebas nuevas de reducción en `AutorizacionesIndependientesD08D14Test`, y el ayudante `ajustarCompromiso` en dos pasos para reducciones;
  - suites afectadas: 1,102 pruebas OK (las 1,100 anteriores, incluidas las dos corregidas, más las 2 nuevas);
  - regresión general única: 1,694 pruebas y 26,555 aserciones OK;
  - `php -l` de los 154 PHP existentes modificados o nuevos, Pint `--test` y `git diff --check`: sin observaciones.
- Tras D-08-bis:
  - 4 pruebas nuevas y 2 adaptadas en `AutorizacionesIndependientesD08D14Test`;
  - pruebas dirigidas (D-08/D-14 y las suites que anulan gastos): 191 OK;
  - regresión general única: 1,698 pruebas y 26,639 aserciones OK;
  - `php -l` (154 archivos), Pint `--test` y `git diff --check`: sin observaciones;
  - ninguna migración se ejecutó sobre bases persistentes: no hay archivos SQLite ni `.env` en el worktree, y las pruebas usan SQLite `:memory:`.

## 6. Certificaciones pendientes en Percona 8.4

1. Nuevo CHECK `cierres_financieros_m105_check` y triggers `_alta` y `_historia` con `SIGNAL` (confirmación incompleta, cambio de justificación, alta «no aplica» sin justificación).
2. `DROP CHECK` y `ADD CONSTRAINT` de la migración sobre una tabla con datos, y `down()` con su negativa.
3. Confirmación concurrente de dos conciliadores: una gana por el bloqueo de la orden y por la unicidad de `cerrada_operacion_id`.
4. Confirmación concurrente con un movimiento económico o con la revocación de la designación.
5. Rendimiento de `participantesGasto` y `participantesPago` (consultas de bitácora) y de `autorizadoresPago`.
6. Aplicación de la migración sobre datos existentes, con la desactualización prevista de las solicitudes pendientes.
7. Pruebas E2E y de seguridad del flujo completo.
8. Primera ronda: CHECK y triggers de `solicitudes_anulacion_gasto` y `solicitudes_cierre_compromiso` con `SIGNAL`; CHECK ampliado de `cierres_financieros` con `devuelto`; autorizaciones concurrentes (dos revisores, o autorizar frente a retirar o registrar un pago).
