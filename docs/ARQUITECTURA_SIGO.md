# SIGO — Arquitectura consolidada de la reestructuración

## M11.4 — Tendencias verificables y validación integral

La ruta autenticada `/tendencias` es de solo lectura. `TendenciaController` valida el grupo antes de consultar; `ResolverFiltrosTendencia` resuelve área y proceso mediante `visiblePara` en cada solicitud. `CatalogoTendencias` ofrece siete grupos implementados en `app/Queries/Tendencias/`. Cada `Serie` declara definición, fuente, fecha y tipo. La agregación por intervalo usa consultas independientes sobre la entidad del hecho, sin unir tareas, comprobantes o pagos a la orden para contarla. No hay nuevas tablas, snapshots, JSON auxiliar, caché, JavaScript ni dependencias. Los gráficos SVG del servidor tienen descripción y tabla de valores equivalente.

| Grupo | Hechos fechados verificables | Fecha vigente o clasificación actual | Exclusiones |
|---|---|---|---|
| Órdenes | Registro `created_at`; finalización `fecha_cierre` solo en estado terminal; transición a cancelada | `fecha_limite`; estado actual por mes de creación | `en_revision` no es finalizada; no hay fotografía de estados pasados |
| Actividades | Registro; `fecha_completada`; tareas registradas y `cerrada_at` cuando completadas | Fecha límite y estado actual | Una tarea no multiplica la actividad |
| Tickets | Registro; asignaciones históricas; verificaciones conformes; derivaciones a correctivo | Estado actual por mes de registro | Sin SLA (D-03); `cerrado_at` no se usa para historia de reaperturas |
| Mantenimiento | Orden preventiva generada, reporte correctivo, fin real registrado de intervención | Ocurrencias ya registradas por fecha programada y estado actual | Fecha prevista calculada no equivale a orden; `fin_real` es el valor vigente y puede corregirse |
| Proyectos | Registro; decisión conforme del entregable | Fecha comprometida vigente; estado actual de la orden central | Sin porcentaje físico histórico; Operador no recibe agregados de entregables fuera de su asignación |
| Reservas | Registro; movimientos reales de entrega y devolución | Inicio y solapamiento de reservas actualmente no canceladas, según `[inicio, fin)` | Sin disponibilidad histórica; la cancelación posterior cambia la serie de planificación |
| Economía | Presentación y aprobación presupuestaria; activación de compromiso; confirmación/anulación de gasto; registro de pago; evaluación y solicitud de cierre | Ningún saldo histórico | Cada importe en su moneda; compromiso, gasto y pago son hechos distintos; no hay cierre confirmado |

El período predeterminado abarca los últimos 12 meses civiles, incluido el actual. Hay agrupación ISO semanal, mensual y trimestral, con máximo 53, 24 y 12 intervalos respectivamente. La consulta incluye el intervalo anterior equivalente solo para comparar conteos de hechos: `(actual − anterior) / anterior × 100` con `BigDecimal` y un decimal HALF_UP. Con base cero se muestra «Sin base comparable» o «Sin variación». Una fuente válida sin eventos produce cero; una fuente sin cobertura produce «No disponible». Las fechas civiles se agrupan sin desplazamiento; los instantes persistidos en UTC se convierten a `Operacion::ZONA` para asignar el día. Las fechas elegidas se expanden a los límites completos de la semana, mes o trimestre, y la pantalla muestra el rango aplicado.

La economía usa `Dinero` y separa monedas, sin sumar importes de monedas distintas ni tomar R6 como historial: R6 conserva acumulados actuales por orden. Una aprobación posterior constituye otro evento, no reemplaza el anterior en la serie. La anulación de gasto se presenta en serie distinta, nunca como ingreso. No se reconstruyen saldo, disponibilidad, desviación ni estado financiero de una fecha pasada. El panel M11.1 muestra estados y acumulados actuales; el calendario M11.2 muestra programación vigente; los reportes M11.3 conservan sus propios criterios y exportaciones. Sus cifras no se fuerzan a coincidir cuando miden conceptos diferentes.

**Preparación para producción.**

| Grupo | Estado y evidencia requerida |
|---|---|
| Validado localmente | Tendencias, permisos, filtros, tablas accesibles e integración M11 sobre SQLite temporal mediante PHPUnit y navegador, sujetos a los resultados de la validación de esta entrega. |
| Implementado, pendiente de certificación | Concurrencia, triggers, índices y rendimiento en Percona 8.4; interoperabilidad XLSX en Microsoft Excel; evaluación y corrección de avisos de dependencias. |
| Pendiente de decisión institucional | SLA de tickets D-07, autoridad y extinción contractual D-04/D-05, mantenimiento por uso D-08, notificaciones D-10 y cierre financiero definitivo RF-086. |

La certificación de Percona requiere un entorno aislado: transacciones concurrentes de reservas, autorizaciones y pagos; duplicados de compromisos; restricciones y triggers; compatibilidad de migraciones; integridad referencial; planes de índices y agregados frente a SQLite. Ninguno de esos resultados puede inferirse de las pruebas SQLite.

**Auditoría de dependencias (Composer, 27/11/2026).** `composer audit` informa 15 avisos en siete paquetes. El catálogo de Composer marca uno `low`, uno `medium` y trece sin severidad informada; «sin severidad» no significa riesgo nulo. Las versiones mínimas siguientes se deducen del límite superior de los rangos afectados de la rama instalada y requieren verificar compatibilidad antes de actualizar:

| Paquete instalado | Avisos PKSA | Severidad informada | Primera versión fuera del rango afectado |
|---|---|---|---|
| `laravel/framework` 12.70.0 | `yxbx-3c9s-cjt9` | baja | 12.71.0 |
| `symfony/http-foundation` 7.4.21 | `nxjs-s6hn-vb6m`, `7b9s-mkdg-qfhs`, `qgp8-6q73-5w6n`, `mfk7-7n9q-vfyt`, `24ph-xkrh-y79j` | no informada | 7.4.23 |
| `symfony/http-kernel` 7.4.21 | `k1tg-4k6j-w4xf`, `3gxv-7xhq-mgmz` | no informada | 7.4.24 |
| `symfony/mailer` 7.4.19 | `vqxj-j8fm-1q3k`, `9r8k-3vgs-8f3v` | no informada | 7.4.24 |
| `symfony/mime` 7.4.19 | `wtxr-p26d-nn42` | media | 7.4.22 |
| `symfony/routing` 7.4.21 | `pbtx-4qgh-mmkh`, `2vy6-qchn-f13r`, `y8c5-1b7f-r1gj` | no informada | 7.4.24 |
| `symfony/yaml` 8.1.9 (desarrollo) | `nktx-f1n1-b4yd` | no informada | 8.1.11 |

En SIGO se usan rutas y URL, carga de archivos con comprobación MIME y avisos de autenticación; por ello los avisos de `routing`, `http-*`, `mime` y `mailer` requieren evaluación específica. El aviso de `yaml` afecta una dependencia de desarrollo, pero debe comprobarse si procesa contenido no confiable en herramientas o CI. El aviso de concurrencia de Laravel no prueba exposición sin identificar uso de su API. No se modificó `composer.lock`. Una actualización posterior, autorizada y acotada, deberá repetir PHPUnit, permisos y 2FA, enlaces de recuperación, descargas privadas, PDF/XLSX, Playwright móvil y `composer audit`; no declarar aptitud de producción mientras los avisos permanezcan sin resolver o evaluar.

**Validación local de M11.4 (27/11/2026).** PHPUnit completo con `C:\php84\php.exe`: 1,231 pruebas, 17,284 aserciones, salida 0 y pico 170 MB; las nueve pruebas dirigidas de tendencias aportan 83 aserciones. Pint, Vite con `envDir` y salida aislados, `git diff --check`, `composer validate` y `composer check-platform-reqs` pasaron. Playwright sobre `127.0.0.1`, copia SQLite y almacenamiento temporal: 36 comprobaciones finales, cero fallos, cero HTTP 500/errores JavaScript; incluyó 1440 y 390 px, teclado, permisos, navegación M11.1–M11.3 y respuesta PDF/XLSX. Los tests M11.3 verifican firma/contenido PDF y estructura/celdas XLSX; la apertura en Microsoft Excel sigue pendiente. Un intento anterior del recorrido móvil cargó CSS antiguo del arnés y se corrigió sirviendo el build aislado; una ejecución de PHPUnit tuvo un fallo intermitente de extracción PDF preexistente, que pasó aislado y en dos suites completas. Con 24 órdenes, `/tendencias` ejecutó 8 consultas SQL sin escrituras en la prueba SQLite; una carga local observada tomó 522 ms para tendencias y 637 ms para `/panel` (una muestra, no una garantía ni medición de Percona). La SQLite persistente conservó el SHA256 `994A3DE3EC32FAFAEA03F2C1F7035ADBCC83B24BB5A9ECDE2649F833F5BCADDD`; el inventario privado conservó un archivo de 14 bytes y la misma huella. No se hizo commit, push ni despliegue.

## M11.3 — Reportes institucionales y exportación PDF/XLSX (implementación local, pendiente de validación)

**Una definición, tres salidas.** Cada reporte es una subclase de `App\Support\Reportes\DefinicionReporte` en `app/Queries/Reportes/`. La subclase declara columnas tipadas, criterios de fecha, filtros admitidos, estados y tipos permitidos, y los métodos `contar`, `filas`, `totales` y `notas`. La vista previa (`reportes.index`), el PDF (`GeneradorPdf`, dompdf) y el XLSX (`GeneradorXlsx`, openspout) consumen esa misma definición. El controlador solo autoriza, resuelve filtros, cuenta, genera y responde. No existen tablas nuevas, migraciones ni reportes guardados.

| Clave | Contenido | Criterio temporal (elegido explícitamente) | Notas |
|---|---|---|---|
| `operaciones` (R1) | Órdenes visibles | Fecha límite, inicio, solapamiento de vigencia o registro | El atraso es «No aplica» en estados terminales. La fecha de finalización solo aparece si la orden está Finalizada; «En revisión» no se presenta como finalizada. |
| `actividades` (R2) | Actividades con conteos de tareas (`withCount`) | Límite, inicio o completada (instante UTC convertido a día local) | Una fila por actividad: las tareas no multiplican filas. |
| `mantenimiento` (R3) | Secciones en orden fijo: ocurrencias registradas, órdenes correctivas (fecha de reporte en día local) y fechas previstas | Período | Las fechas previstas salen de `CalendarioInstitucional::fechasPrevistas`, la misma regla del calendario M11.2. Se marcan «Previsto: no generado» y no tienen orden ni resultado. El resultado de una ocurrencia solo procede de `IntervencionMantenimiento`. |
| `tickets` (R4) | Tickets visibles | Registro o cierre | Sin descripción ni SLA (D-03). La orden derivada solo se muestra si es visible; si no, «Fuera de tu alcance». |
| `proyectos` (R5) | Proyectos con su orden central | Límite o inicio de la orden central | Cumplimiento de entregables mediante `IndicadoresEntregablesProyecto`. Los contratos se cuentan solo con `viewAny Contrato` y sin importes. |
| `reservas` (R5) | Reservas | Solapamiento `inicio < fin_período` y `fin > inicio_período` (UTC, fin exclusivo) | El enlace al recurso solo se emite si el usuario puede verlo. No calcula disponibilidad. |
| `economico` (R6) | Órdenes con presupuesto, gasto confirmado o pago registrado | Límite, inicio o registro de la orden | Detalle en el párrafo siguiente. |

**R6.** Requiere `presupuestos.consultar` y `viewAny Operacion`; el Operador recibe 403 en la vista previa y en ambas descargas.
- **Importes acumulados:** son los acumulados de cada orden a la fecha y hora de generación. El período elegido solo selecciona órdenes (por su fecha límite, de inicio o de registro) y no limita compromisos, gastos ni pagos. Así lo indican la descripción del reporte, la línea de filtros (vista previa, PDF y XLSX) y la primera nota de interpretación.
- **Cifras:** se calculan por lotes con la misma semántica que `ConciliacionEconomica` (M10.5). La fila de la moneda del presupuesto lleva la desviación solo cuando es comparable; los importes en otras monedas van en filas propias, sin desviación.
- **Totales:** son los de `IndicadoresEconomicos` (M11.1), por moneda; nunca se suman monedas ni se usa float en los cálculos.
- **Cierre:** una solicitud de cierre se presenta como «pendiente de autorización (no confirmado)». «Cierres financieros confirmados» figura como no disponible (D-04/D-05).

**Seguridad.**
- **Filtros:** `ConsultarReporteSolicitud` aplica formatos y rangos, y `ResolverFiltrosReporte` aplica listas permitidas por reporte. Rechaza filtros no admitidos, fechas invertidas, más de 366 días, estados y tipos ajenos al reporte, y área, proceso o proyecto que no sean `visiblePara`; en ese caso usa un mensaje genérico que no revela si existen. Los parámetros de orden, columnas o SQL se ignoran.
- **Permisos:** la autorización (404 para un reporte inexistente, 403 sin permiso) precede a cualquier consulta de negocio y se repite en cada descarga.
- **Descargas:** la ruta `throttle:reportes` limita a 30 por minuto y por usuario. El nombre del archivo lo fija el servidor (`SIGO_{clave}_{AAAA-MM-DD}.{pdf|xlsx}`). Las respuestas llevan `attachment`, `nosniff` y `no-store, private`.
- **Temporales:** `DirectorioTemporal::usar` crea un subdirectorio aleatorio 0700 en el directorio temporal del sistema, bajo una base propia del usuario del sistema y de la instalación (`sigo-reportes-{uid}-{huella}`, para que varios sitios del mismo servidor no compartan ni bloqueen la base), y lo borra en `finally`, también cuando hay error. Nada se escribe en `storage/` ni en discos públicos.
- **XLSX:** todo el texto se escribe como `StringCell`, así que los valores que empiezan por `=`, `+`, `-`, `@`, tabulador o retorno de carro quedan literales y el archivo no contiene `<f>`. Los códigos son texto (conservan ceros iniciales). Las fechas son fechas de Excel con componentes civiles, sin desplazamiento. Los importes de hasta 15 cifras significativas (la precisión de Excel, que incluye `Dinero::MAXIMO`) se escriben como números con formato `#,##0.00`. Los de más cifras, como un total que suma varias órdenes, se escriben como texto exacto alineado a la derecha y nunca se redondean. La moneda va en columna aparte. Mientras se genera el archivo, `precision=-1`: openspout convierte el float en texto con esa directiva, y con el valor 14 por defecto redondeaba 9999999999999.99. El valor original se restaura en `finally`. No hay hojas, filas ni columnas ocultas.
- **PDF:** dompdf funciona con recursos remotos, JavaScript y PHP desactivados, y usa Helvetica, así que el texto es extraíble. La salida va escapada por Blade y no incluye imágenes, enlaces ni comprobantes. Las filas se dividen en tablas de 100 para contener tiempo y memoria.
- **Auditoría:** cada descarga registra `reporte.exportado` mediante `RegistrarAuditoria::registrarExportacion`, solo con reporte, formato, filas, resultado (`generada` o `rechazada_limite`) y alcance, sin importes ni filtros. La vista previa no se audita y no se escribe ningún dato de negocio.

**Límites y medición** (SQLite local, PHP 8.4; mediciones orientativas, no una certificación de producción):
- Vista previa: 25 filas por página; con 1392 órdenes responde en unos 0,3 s.
- XLSX: hasta 10 000 filas; 1392 filas en 0,2 s y unos 32 MB de pico.
- PDF: hasta 500 filas, unos 2,5 s y 146 MB de pico. Con 1000 filas tardaba 7,2 s y llegaba a 246 MB, por eso el límite se fijó en 500.
- Por encima del límite, la descarga redirige con un mensaje y se audita `rechazada_limite`.
- El número de consultas no crece con el número de filas.
- No se garantiza una instantánea transaccional entre el conteo y la generación.

**Integraciones.** El menú «Reportes» se muestra si hay algún reporte disponible para el rol. El panel M11.1 añade enlaces a los reportes permitidos, sin cambiar sus métricas ni transferir filtros. M11.2 se reutiliza a través de `fechasPrevistas`, sin una segunda tabla de calendario. Las dependencias autorizadas para esta fase son `dompdf/dompdf` ^3.1 y `openspout/openspout` ^5.15.

## M11.2 — Calendario institucional y notificaciones internas (implementación local, pendiente de validación)

**Calendario (`/calendario`, solo lectura).** `CalendarioController` valida parámetros y calcula el período; `App\Queries\Calendario\CalendarioInstitucional` construye los eventos a partir de consultas ya limitadas por `visiblePara` (mismo criterio que las Policies `view`). El Operador solo ve entregables en los que participa (`EntregableProyectoPolicy::view` por fila) y el enlace de una reserva solo se emite si puede ver el recurso. No se crea, mueve ni aprueba nada desde el calendario, y consultarlo no escribe en la base (ni ocurrencias, ni órdenes, ni avisos).
- **Fuentes con fecha real:** órdenes (`fecha_inicio` y `fecha_limite`, nunca la fecha de creación); actividades (inicio y límite); tareas (límite); ocurrencias M6 (`fecha_programada` con su estado); hitos (`fecha_inicio` y `fecha_fin`); entregables (`fecha_comprometida`); contratos (inicio y vencimiento); garantías (vencimiento); reservas (`[inicio, fin)`).
- **Categorías:** una orden con `ordenCorrectiva` es «correctivo», sin repetirla por su ticket. Una orden generada por una ocurrencia es «preventivo» y la ocurrencia generada no se repite.
- **Fechas previstas:** se calculan con `CalendarioPreventivo::siguienteDespuesDe`. Solo se usan planes activos con periodicidad programable, desde hoy y desde la `proxima_fecha` del plan, y solo para fechas sin ocurrencia registrada. Se marcan «Previsto», con un máximo de 62 por plan y por consulta.
- **Sin fuente de vencimiento (se excluyen, no se inventan):**
  - tickets: no tienen fecha límite ni SLA;
  - solicitudes de autorización y de cierre financiero: solo tienen fecha de creación;
  - gastos y pagos: son registros económicos;
  - proyectos: no tienen fechas propias; aparecen a través de su orden central.
- **Estructura del evento:** `id` estable (`tipo-origen-tipoFecha-AAAA-MM-DD`), tipo, origen, tipo de fecha, título seguro (código y nombre, sin importes), inicio, fin, día completo, estado real, categoría, URL interna, contexto mínimo y marca `previsto`.
- **Vistas:** mes (cuadrícula de lunes a domingo), semana y agenda.
- **Filtros:** tipos, área y proceso visibles (validados en servidor como en `/panel`). El estado solo se puede filtrar con un único tipo que tenga enum propio: órdenes, actividades o reservas.
- **Navegación:** anterior, siguiente y hoy; la agenda conserva su duración. Seleccionar un evento (`evento=id`) muestra su detalle con «Volver al calendario». Un id fuera del alcance o del período responde «Evento no disponible» sin revelar datos.
- **Rango:** días civiles incluidos, como máximo 62 (la cuadrícula mensual usa hasta 42). Fechas entre 2000 y 2099. Las consultas usan solapamiento. Un parámetro inválido redirige a `/calendario` con el error `filtros` o `estado`.
- **Zona horaria:** no se fija zona en el controlador. Las fechas civiles se leen como texto `Y-m-d` y no se desplazan aunque cambie la zona del servidor. Las reservas (UTC) se presentan en `Operacion::ZONA`, con fin exclusivo: una reserva que termina a las 00:00 no ocupa ese día y una que cruza la medianoche aparece en ambos días.
- **Coste:** número de consultas constante respecto del número de eventos.

**Notificaciones internas (`/notificaciones`).** Usan el canal `database` de Laravel sobre la tabla estándar `notifications`. La migración aditiva `2027_10_15_000001` añade `clave` única para la idempotencia y su reversión se niega si hay avisos. `AvisoInterno` es síncrono y sin colas, y solo guarda texto plano mínimo: tipo, título, mensaje y entidad. No incluye importes, datos bancarios, tokens, rutas privadas, nombres de archivo, motivos ni comentarios. `CanalAvisoInterno` ignora la violación de unicidad. `NotificarEvento` entrega con `DB::afterCommit`: sin avisos si la transacción se revierte, sin duplicados, sin el actor y solo a cuentas activas al entregar. Un fallo del aviso se registra sin datos sensibles y no interrumpe la operación confirmada. La clave es `tipo:entidad:id:transición:destinatario`.

| Evento (acción existente) | Destinatario determinable | Transición |
|---|---|---|
| Actividad creada (`CrearActividad`) | Responsable | `creacion` |
| Actividad reasignada (`ActualizarActividad`) | Nuevo responsable | evento de auditoría |
| Ticket asignado o reasignado (`AsignarTicket`) | Operador asignado | número de asignación |
| Autorización técnica (`SolicitarAutorizacion`) o presupuestaria (`PresentarPresupuesto`) solicitada | Aprobadores designados activos del área que cumplen `decidirAutorizacion`, excluidos el solicitante y el autor de la versión (`DestinatariosAviso`) | id de solicitud |
| Autorización decidida (`DecidirAutorizacion`) | Solicitante | id de solicitud + decisión |
| Recepción técnica solicitada (`SolicitarRecepcion`) | Revisores que cumplen `revisarRecepcion`, excluido el solicitante | id de recepción |
| Reserva registrada o cancelada para una actividad (`CrearReserva`, `CambiarEstadoReserva::cancelar`) | Responsable de la actividad | id de reserva |

- **Sin aviso, porque requieren política institucional (D-04/D-05/D-10):** vencimientos, escalamientos, jefes de área, cierre financiero y avisos a Administradores.
- **Recordatorios:** son indicadores calculados al consultar `/notificaciones` (actividades propias vencidas o que vencen en 7 días). No hay cron, scheduler, colas, correo, SMS, push ni WebSockets.
- **Centro de notificaciones:** cada consulta parte de `$user->notifications()`, así que un UUID ajeno responde 404. Ofrece listado paginado (20), filtro de no leídas y tipo, marcar una o varias seleccionadas como leídas (idempotente; los ids ajenos se ignoran) y «Abrir» (POST). «Abrir» marca la notificación como leída, reautoriza la entidad con su Policy `view` y, si ya no hay acceso, redirige con un mensaje genérico. Las vistas GET no escriben nada. Marcar como leída solo cambia `read_at`; no altera estados de negocio ni aprueba nada.
- **Campana y panel:** la campana del encabezado muestra el número sin leer, con `aria-label` textual, y añade una consulta por página. El panel M11.1 solo añade accesos al calendario y a notificaciones, con el contador; sus métricas no cambian.

## M11.1 — Panel de control operativo (implementación local)

La ruta autenticada `/panel` consulta los registros actuales sin persistir contadores ni alterar estados. `PanelOperativo` agrega por separado operaciones, actividades, tickets, proyectos, mantenimiento y reservas. Los filtros de área y proceso se validan contra opciones visibles en el servidor. Las órdenes atrasadas usan `fecha_limite` anterior al día operativo y excluyen estados terminales; `en_revision` permanece distinto de `finalizada`. Los tickets abiertos excluyen `cerrado`; la prioridad crítica procede del enum. Las devoluciones vencidas son reservas `en_uso` con fin anterior al momento de consulta. El conteo de recursos no representa disponibilidad por período o capacidad. El cumplimiento de los cinco proyectos recientes reutiliza `IndicadoresEntregablesProyecto` y no representa avance físico ponderado.

La sección financiera solo existe para cuentas con `presupuestos.consultar`; agrupa importes exactos por moneda, con la última versión estimada y la última aprobada de cada presupuesto, compromisos activos, gastos confirmados y pagos registrados. No une relaciones uno a muchos ni suma monedas; una moneda histórica sin catálogo se identifica por ID. Muestra solicitudes de cierre pendientes y dirige a la conciliación por orden. No afirma cierre confirmado. Las solicitudes técnicas pendientes (solo `tipo = tecnica`; las presupuestarias de M10.1 comparten motor pero no se cuentan) son consultables, pero su decisión se revalida en M5. Los listados se limitan a cinco filas y las distribuciones usan agregados SQL separados. El gráfico de operaciones utiliza `progress` con valor numérico y lista textual equivalente. No hay caché compartida ni tablas nuevas. Metas, SLA, calendario, exportaciones e histórico avanzado quedan pendientes.

Verificación M11.1 (`IntegridadPanelM111Test`, SQLite en memoria): sin doble conteo con relaciones múltiples (actividades, tareas, ticket derivado, dos contratos, dos pagos, dos comprobantes, reservas); cifras financieras iguales a la suma de `DisponibilidadPresupuestaria`, `GastosReales`, `PagosRealizados` y a la conciliación M10.5; aislamiento por rol, área, proceso y revocación entre solicitudes; el Operador no recibe importes ni atributos financieros en HTML o JSON. Consultas por solicitud constantes con datos representativos (Administrador 32, Supervisor 40, Operador 24). Los únicos filtros son área y proceso; todos los indicadores son de estado actual o acumulados y no existe filtro temporal hasta definir una regla por métrica. El agregado económico incluye presupuestos de órdenes canceladas (sin compromisos activos por regla M10.2), por lo que su «disponible» refleja la definición M10.2 por orden y no capacidad ejecutable.

## Revisión M5.4 en curso — recepción técnica

La autorización técnica permite ejecutar el alcance aprobado; la recepción certifica el trabajo presentado. Son registros y decisiones distintos. La solicitud bloquea la orden, verifica ejecución y conserva huella, resumen, solicitante y referencia a la autorización vigente. Un doble envío autorizado devuelve validación de recepción, sin duplicar filas.

- **Conforme:** conserva la orden en revisión. No equivale a finalizar ni omite los controles de M7/M10.
- **Devuelta:** exige motivo y devuelve la orden a ejecución mediante transición auditada. Un cambio de alcance exige nueva autorización técnica antes de ejecutar/reenviar.
- **Rechazada:** exige motivo, conserva revisión y bloquea finalización. El responsable de gestión puede devolver a ejecución con motivo o cancelar; no sobrescribir la decisión anterior.
- **D-07 provisional:** revisor designado como aprobador técnico del área, con alcance vigente, distinto del supervisor a cargo, responsables de actividades y solicitante de recepción. Ser Administrador no concede conformidad automáticamente. Ratificación institucional pendiente.
- Cada reenvío conserva el historial anterior y su vínculo. Decisiones solo sobre la última recepción pendiente, con huella vigente y escritura condicional. El bloqueo de orden y recepción protege la transacción; conflictos de escritura generan un error controlado sin decisión ni auditoría parcial.
- Órdenes históricas iniciadas antes de M5.3 pueden solicitar recepción sin inventar una autorización anterior. Las nuevas reglas no reescriben su historial.
- Los errores de autorización y recepción se presentan solo en el formulario correspondiente; el origen lo fija el servidor antes de validar.
- La migración `2026_12_23_000001_crear_recepciones_de_ordenes.php` añade únicamente la tabla de recepciones. Su reversión rechaza tablas con historial; no utilizar borrados para sortear esa protección.

**Corrección complementaria implementada:** `ActividadPolicy::agregarEvidencia` separa la carga de archivos del permiso de notas. Para una actividad completada exige orden en ejecución, autorización técnica aprobada con huella vigente, alcance del actor, responsable asignado o gestor autorizado, ausencia de recepción pendiente y última transición revisión → ejecución con motivo. Esta transición puede proceder de una devolución o del retorno explícito permitido tras revisión. No basta con tener una devolución antigua si la última transición ya no habilita corrección.

Se reutilizan el endpoint, Form Request, almacenamiento privado y auditoría de evidencias. La acción reautoriza después de bloquear orden y actividad; crea un archivo UUID nuevo y una fila con actor/fecha. No cambia estado, responsable, descripción, fechas ni versión de la actividad; no sobrescribe archivos anteriores. Las notas siguen sujetas a la política anterior. No se amplía la excepción histórica de M5.3: el complemento requiere aprobación vigente. Añadir evidencia no altera el alcance autorizado; sí cambia la huella de ejecución que debe comprobar la nueva recepción. No se crea otra actividad para suplir la evidencia faltante.

Validación E2E realizada con Playwright en 127.0.0.1:8767 y SQLite temporal cuyo destino efectivo se comprobó mediante `PRAGMA database_list` antes de escribir. Recorrido: Administrador designa aprobador, Supervisor solicita autorización, revisor aprueba, Operador ejecuta, recepción devuelta, complemento, reenvío conforme, rechazo y retorno motivado. Se verificaron bloqueo de cierre, permisos de Auditor, validación de motivo, teclado y anchos 1440/390 px. Sin errores JavaScript ni HTTP 500. Artefactos locales ignorados: `storage/framework/testing/m54/resultado.json`, `escritorio.png` y `movil.png`.

**Pendientes institucionales:** ratificación de D-07 e integración M7/M10; el cierre definitivo permanece bloqueado. La prueba de conflicto equivalente a M5.3 simula el bloqueo en memoria; no acredita concurrencia real entre procesos ni comportamiento de Percona.

**Producto:** Sistema Integral de Gestión de Operaciones, Mantenimiento y Proyectos.
**Rama:** `feature/sigo-redisenio`. **Revisión documental:** 24/11/2026.
**Estado:** once módulos adoptados. F1.1 (procesos/subáreas), F1.2 (nuevo M3, activos) y F1.3 (catálogo M4) fueron autorizadas por el usuario; D-01/D-02 confirmadas y D-03 confirmada en lo que define F1.2. Las decisiones de F1.3 (§12) están pendientes de validación. Las demás funcionalidades y la aplicación de migraciones sobre datos existentes requieren revisión separada. Las secciones 10, 11 y 12 actualizan los contratos de F1.1, F1.2 y F1.3 (la §17 describe M6.1, planes preventivos, la §18 M6.2, programación automática, la §19 M6.3, intervenciones e historial técnico, la §20 M6.4, mantenimiento correctivo, y las §21–§24 M7.1–M7.4, tickets; todas pendientes de validación); las referencias a preparación documental describen F0.

Documentos relacionados: [requerimientos y decisiones](REQUERIMIENTOS_SIGO.md), [plan y fase F1](PLAN_DESARROLLO.md), [pantallas reales](MAPA_PANTALLAS.md), [convenciones](../AGENTS.md).

## 1. Base y límites de certeza

M1–M4 anteriores están implementados y validados según el usuario. La revisión estática confirma `users`, `areas`, `area_supervisor`, `operaciones`, `actividades`, `tareas`, notas, evidencias e historiales. Recursos y reservas preliminares están preservados en `ee80efc`; su presencia no acredita validación final. `87c949b` identifica M4 anterior y `21fb41e` el resguardo documental previo. No se ejecutó Laravel ni se consultaron bases en esta preparación.

El alcance académico se recoge de las directrices del usuario y de la especificación previa. Los DOCX/XLSX/PDF citados allí no fueron revalidados directamente en esta revisión; ver procedencia y pendientes en requerimientos. Las cifras de ejemplo (8 procesos, 43 tipos y 345 actividades) no son límites ni inventario real. Los 21 diseños nuevos y 25 anteriores son referencias visuales, no evidencia de funciones construidas.

## 2. Once módulos y equivalencia con el código anterior

La numeración M1–M11 de este documento siempre es la nueva. Al mencionar implementación anterior se utiliza explícitamente «anterior».

| Módulo objetivo | Responsabilidad | Base / estado |
|---|---|---|
| M1 Usuarios, roles y permisos | Cuentas, acceso, perfil, cuatro roles y alcances | M1 anterior; ampliar políticas de los dominios nuevos |
| M2 Organización, procesos y subáreas | Áreas administrativas separadas de procesos configurables y subáreas opcionales | M2 anterior + entidades nuevas |
| M3 Activos y equipos | Tipos, activos individuales, ubicación, ficha, estado técnico, lecturas e historial | Nuevo |
| M4 Catálogo de actividades y planificación periódica | Plantillas, aplicabilidad, metas, criterios y reglas de periodicidad reutilizables | Nuevo catálogo; no convertir actividades ejecutadas en plantillas |
| M5 Órdenes de trabajo y ejecución | Planificar, autorizar, ejecutar actividades/tareas, supervisar y cerrar trabajos | Núcleo M3–M4 anteriores |
| M6 Mantenimientos | Planes preventivos, ocurrencias e intervenciones preventivas/correctivas; historial técnico | Nuevo; toda ejecución usa M5 |
| M7 Tickets e incidencias | Reporte, clasificación, atención, derivación, resolución y verificación | Nuevo; diseños del M6 anterior reutilizables |
| M8 Proyectos y contratos | Proyectos internos/externos/mixtos, contratistas, contratos, hitos, entregables y recepción | Nuevo |
| M9 Recursos y reservas | Capacidad, períodos, conflictos, entrega, liberación y cancelación | M5 anterior preliminar preservado |
| M10 Presupuestos, gastos y pagos | Estimación, presupuesto versionado, compromisos, gastos, pagos y conciliación | Nuevo; control económico operativo, no contabilidad completa |
| M11 Dashboard e informes | Indicadores definidos, filtros e informes PDF/XLSX autorizados | M7–M8 anteriores planificados |

| Módulo anterior | Destino nuevo | Conservación concreta |
|---|---|---|
| M1 Usuarios, roles y permisos | M1 | Autenticación, recuperación, perfil, invitaciones, cuenta activa y cuatro roles |
| M2 Áreas organizacionales | M2 | `areas`, `users.area_id`, `area_supervisor`; añadir procesos sin renombrar áreas |
| M3 Operaciones | M5 | `operaciones`, transiciones, reprogramaciones, políticas y filtros |
| M4 Actividades y tareas | M5; relación futura con M4 | `actividades`, `tareas`, notas, evidencias e historiales; catálogo nuevo separado |
| M5 Recursos y reservas, preliminar | M9 | `recursos`, `reservas_recursos`, acciones de ocupación y controles asociados |
| M6 Incidencias y evidencias, planificado | M7 + documentos transversales | Reutilización de diseños; evidencia de actividades ya existente se conserva |
| M7 Dashboard e indicadores, planificado | M11 | Referencias visuales, no backend terminado |
| M8 Informes PDF y Excel, planificado | M11 | Mantener PDF y XLSX reales como requisito; CSV no sustituye ninguno |

**Transversales:** auditoría, notificaciones internas, documentos privados y seguridad. Aprobaciones y programación pueden usar servicios compartidos, con M5/M10 y M4/M6 como responsables de negocio. El despacho es navegación, no M0 ni un módulo adicional.

No renombrar tablas, carpetas, rutas o claves de permisos por numeración. Los identificadores existentes `operaciones.*` y `actividades.*` siguen vigentes hasta una transición explícita y probada.

## 3. Conceptos, relaciones e invariantes

| Concepto | Definición y relaciones conceptuales |
|---|---|
| área administrativa | Unidad de pertenencia y supervisión de usuarios. Conservar relaciones actuales; no equivale a un proceso técnico. |
| Proceso dinámico | Línea de trabajo administrable sin deploy. F1.1 confirmado: área 1:N procesos, `procesos.area_id` opcional y explícito. Ese vínculo no concede permisos ni cambia los `area_id` anteriores. |
| Subárea | Hija de un único proceso; proceso 1:N subáreas, admitiendo cero. F1.1 confirmado: un nivel; el padre permanece fijo tras el alta. |
| Tipo de activo | Clase genérica configurable, reutilizable entre procesos. Propuesta N:M `proceso_tipo_activo` para aplicabilidad; no es un equipo físico. |
| Activo individual | Identidad única, un tipo, un proceso y cero/una subárea del mismo proceso. Un proceso puede no tener activos. Separar habilitación administrativa de estado técnico: una avería no debe impedir solicitar correctivo. |
| Plantilla de actividad | Nueva `catalogo_actividades`: definición, meta, criterios y periodicidad. Aplicabilidad mediante relaciones explícitas a proceso, subárea, tipo o activo; validar consistencia, no aceptar IDs arbitrarios. |
| Actividad ejecutada | `actividades` pertenece obligatoriamente a `operaciones`; tiene responsable, tareas, fechas, avance y evidencia. Referencia opcional a plantilla/versión, conservando copia de criterios utilizados. |
| Orden de trabajo | `operaciones` conserva ID, código, área, supervisor, fechas y estados. Añadir proceso obligatorio para altas del nuevo flujo; subárea/activo opcionales. Filas históricas pueden quedar sin contexto nuevo hasta clasificación revisada. |
| Plan y ocurrencia preventiva | M4 ofrece plantilla/regla; M6 vincula alcance, plantilla/versiones, responsable y disparador. Plan 1:N ocurrencias; cada ocurrencia genera como máximo una OT mediante vínculo único. No duplicar planificadores entre módulos. |
| Intervención | Registro técnico de M6 asociado a una OT de M5: diagnóstico, solución, tiempos, evidencias y referencias de costo. Propuesta: una intervención por OT; si se necesita otra unidad de registro, concretarla antes del esquema. |
| Ticket | Entidad independiente que puede existir sin OT. Puede derivar a una orden correctiva o proyecto; cada derivación conserva origen y destino, sin copiar el expediente ni duplicar costos. Cantidad de derivaciones y cierre se ratifican en D-07. |
| Proyecto | Entidad especializada M8. Propuesta inicial: un proyecto vinculado a una operación coordinadora, con hitos y entregables; no exigir activo. No asumir múltiples OTs subordinadas sin definir agregación y cierre en D-06. |
| Contratista / persona externa / cuenta | Empresa proveedora, persona ejecutora y usuario autenticable son entidades diferentes. Registrar una persona externa no crea acceso; no exigir cuentas ficticias para representar ejecución. D-06 define habilitación y documentos. |
| Contrato y entregable | Proyecto 1:N contratos; contrato con partes, importe, vigencia y documentos. Entregable pertenece al proyecto/hito y puede vincular contrato; cada presentación conserva recepción conforme/no conforme y versión. |
| Ejecución mixta | Asignaciones por actividad/hito a responsables internos o ejecutores externos/contrato. El rótulo «mixto» por sí solo no demuestra reparto de trabajo ni costos. |
| Recurso reservable | Capacidad retornable. Un recurso individual puede enlazar un activo; un recurso por cantidad no representa automáticamente un equipo único. Vinculación y unicidad explícitas, sin duplicar ficha física. |
| Reserva | `reservas_recursos`: recurso + operación obligatorios, actividad opcional de esa operación; cantidad, período UTC [inicio, fin) e historial. Cancelada/liberada no ocupa; uso vencido no equivale a devolución. |
| Presupuesto | Trabajo 1:N versiones de presupuesto, cada una con partidas. Decisiones de aprobación referencian versión y moneda; evitar presupuestos independientes que dupliquen el total del proyecto y su OT coordinadora. |
| Compromiso, gasto, pago | Compromiso reserva presupuesto; gasto reconoce costo/obligación; pago liquida esa obligación. Propuesta: gasto 1:N aplicaciones de pago; si un pago cubre varios gastos, tabla de aplicaciones con importe. |
| Documentos | Metadatos y archivos privados enlazados a entidad y versión del expediente. Reutilizar evidencia existente; ampliar sin mover sus archivos ni debilitar permisos. |

Las nuevas tablas y cardinalidades son contratos conceptuales para revisión, no migraciones ya creadas. Desactivar conserva historia; nunca convertir una referencia histórica a NULL para ocultar un conflicto de datos.

## 4. Navegación dinámica

**Proceso → Subárea opcional → Activo opcional → Actividad → Acción.** Admitir las cuatro combinaciones: con ambos, solo subárea, solo activo y ninguno. Si un activo tiene subárea, el servidor debe mostrar y validar ese contexto; omitir el selector no puede eludir su alcance. Un activo sin subárea permanece vinculado al proceso.

- Consultar catálogos persistidos y autorizados. El número de procesos es abierto; ningún ejemplo industrial es obligatorio.
- Cambiar proceso limpia subárea, activo, actividad y acción; cambiar subárea limpia activo, actividad y acción; cambiar activo limpia actividad y acción.
- Aplicabilidad: reunir reglas compatibles sin duplicar plantillas. Una regla más específica no concede permisos ni sobrescribe criterios de otra versión. La política de herencia se ratifica en D-03.
- Actividad de catálogo o descripción de trabajo no rutinario según flujo. El ticket puede reportar una necesidad sin diagnosticarla ni crear una actividad ejecutada de antemano.
- Acciones: preventivo, correctivo, ticket, OT general, proyecto y consulta de historial, según permisos, contexto y módulos disponibles. Historial es consulta sin creación de folio operativo.
- Tipos de gestión configurables enlazan flujos admitidos; una etiqueta nueva no genera automáticamente formularios ni reglas de negocio.
- No excluir un equipo averiado del correctivo por confundir avería con baja administrativa. Inactivos/retirados siguen consultables en historia; excepciones de nuevas actuaciones requieren D-03.
- F1 valida y resume contexto, con dependencias pendientes visibles. No presenta un despacho ficticio como autorizado ni habilita funciones aún no construidas.

## 5. Autorización, ejecución, conformidad y cierres

Conservar `borrador → planificada → en_ejecucion → en_revision → finalizada`, y `cancelada` desde transiciones admitidas. No renombrar valores persistidos ni reabrir estados terminales automáticamente. Aprobación, recepción, cierre técnico y financiero se registran aparte.

| Paso | Entrada / decisión | Condición de salida |
|---|---|---|
| Planificar | Contexto, actividades, metas, responsables, período, recursos, modalidad y estimación | Datos coherentes y versión identificada |
| Solicitar autorización | Solicitud técnica y/o económica referida a versión de alcance/presupuesto | Estado pendiente; ejecución bloqueada cuando la autorización sea obligatoria |
| Resolver solicitud | Aprobador autorizado aprueba, rechaza o devuelve con motivo | Actor, momento, resultado y versión conservados; reenvío crea nueva revisión |
| Ejecutar | Permisos, asignaciones y aprobaciones vigentes verificados en servidor | Tareas, avance, evidencias, consumo de capacidad y gastos trazables |
| Solicitar conformidad | Presentación de resultados/entregables | Revisor designado confirma o devuelve para corregir; no autoaprobar por cambiar estado |
| Cierre técnico | Actividades cumplidas, evidencia requerida, recepción conforme, incidencias resueltas y recursos liberados/cancelados según regla | Validación técnica con responsable y fecha; el rechazo conserva trabajo e historial |
| Cierre financiero | Presupuesto/compromisos/gastos/pagos conciliados y obligaciones identificadas | Responsable financiero confirma bajo D-05; no imponer pago total por defecto |
| Finalizar | Cierres técnico y financiero satisfechos y autorizaciones vigentes | Transición final atómica, auditoría y notificaciones posteriores al commit |

Propuesta de autorización: no requerida, pendiente, aprobada, rechazada o devuelta. «No requerida» debe resultar de política explícita, nunca de que el módulo aún no existe. Cambiar alcance, costo o versión relevante invalida la aprobación aplicable según D-04 y exige reautorización. Rechazo no elimina el trabajo; devolución permite subsanar sin borrar la decisión anterior.

Para trabajos sin impacto económico, D-05 puede definir una conformidad financiera «no aplica» justificada. Mientras no se apruebe esa regla, la ausencia de registros económicos no acredita cierre financiero. Cierre técnico y cierre financiero pueden ocurrir en momentos distintos; `fecha_cierre` existente sigue indicando finalización de la operación.

Actualmente `VerificarCierreOperacion` verifica actividades/reservas y bloquea la finalización porque el control de incidencias anterior no está disponible. Esa protección se conserva hasta integrar M7 y los nuevos controles. No eliminarla para mostrar un flujo terminado.

## 6. Flujos especializados y economía

**Preventivo:** plantilla/regla M4 → plan M6 → ocurrencia única → OT M5 → autorización aplicable → ejecución → conformidad → historial y próxima ocurrencia. Fechas reales; meses no equivalen a 30 días ni semestres a 180 días. Uso requiere lecturas confiables; reglas combinadas OR/AND y frecuencias ambiguas dependen de D-08. Cambiar el plan no reescribe órdenes ejecutadas.

**Correctivo:** ticket M7 o necesidad directa autorizada → clasificación/diagnóstico → OT M5 + intervención M6 → reparación/evidencia/costo → verificación técnica → resolución del ticket → cierres. Conservar tiempos de reporte, respuesta, parada y resolución; no cerrar el ticket únicamente por generar la OT.

**Proyecto:** alcance y modalidad → presupuesto/autorización → contratos si aplican → asignaciones internas/externas por hito → entregables y recepción → gastos/pagos → cierre técnico-financiero. La modalidad interna no exige un contratista ficticio. El catálogo no se limita a infraestructura ni a CAPEX.

**Recursos:** revisar el M5 anterior como M9 antes de nuevas integraciones. Actualmente la creación de reservas exige misma área custodio y operación; permitir préstamos entre áreas/procesos sería una nueva política D-12. Mantener bloqueos transaccionales y revisar cancelación, reprogramación y recursos en uso.

**Finanzas:** persistir moneda e importes exactos, no floats. Separar estimado, aprobado, compromiso activo, gasto incurrido y pago. La regla aplicada en M10.2–M10.4 es disponible para nuevos compromisos = autorizado − compromisos activos; registrar un gasto o un pago no libera su compromiso ni vuelve a descontarlo del disponible. El gasto neto y el pagado se informan por separado. Ratificar en D-05 el tratamiento institucional de obligaciones, anulaciones, anticipos y cierre.

Ejemplo de aceptación: presupuesto 1000, gasto 700 y pagos 400 + 300 → costo 700, pagado 700, saldo de esa obligación 0. No costo 1400. Avance físico y financiero se calculan por separado; no reutilizar automáticamente la media actual de actividades como porcentaje contractual ponderado.

## 7. Seguridad, documentos e interfaz

Conservar Administrador, Supervisor, Operador y Auditor. «Aprobador», «revisor» y «externo» son capacidades/condiciones, no roles nuevos. D-02 define permisos y alcance; D-04 límites económicos y segregación. Ser Administrador no implica aprobar cualquier gasto propio. Las consultas actuales globales de Administrador/Auditor no se extienden automáticamente a documentación médica, contractual o financiera.

Seguridad en servidor: autenticación, cuenta activa, CSRF, hashing, tokens, rate limiting, Policies/Gates y filtros consistentes en listados, contadores, detalles, descargas y exportaciones. Registrar auditoría coherente con transacciones; notificar después de commit. Mantener el almacenamiento privado y minimizar datos personales. Audio, DWG, tamaños mayores y documentos médicos de las maquetas requieren D-10 antes de ampliar validaciones.

Monolito Laravel 12/PHP 8.4 con Blade, Tailwind 4 y Vite. SQLite local/pruebas en memoria; Percona 8.4 permanece como objetivo documental, no entorno verificado en esta tarea. Probar concurrencia real en entorno aislado antes de aceptar reservas y aprobaciones para ese motor. No se autoriza acceso a Oracle Cloud, Dploy ni respaldos.

Usar `DESIGN.md` como referencia visual y componentes Blade existentes. Resolver sus discrepancias entre tokens y texto antes de trasladarlos; no importar CDN, datos estáticos ni JavaScript de demostración como lógica de negocio. PDF y XLSX reales pertenecen a M11. Auditoría no promete inmutabilidad criptográfica. QR/offline, biometría, SSO, IoT, predicción y certificaciones no nacen como requisitos por aparecer en Stitch.

## 8. Migración compatible y conservación de datos

1. **Inventariar en fase autorizada:** esquema mediante migraciones/código; posteriormente, copia aislada y conteos/invariantes de datos autorizados. No leer SQLite real durante esta tarea.
2. **Expandir:** crear nuevas tablas y relaciones mediante migraciones nuevas. Conservar `users`, `areas`, `area_supervisor`, `operaciones`, `actividades`, `tareas`, `evidencias`, `eventos_auditoria` e historiales. No modificar migraciones históricas.
3. **Compatibilizar:** relaciones nuevas nullable en tablas pobladas, sin valores ficticios. Las altas del flujo nuevo sí exigen contexto coherente; las rutas anteriores conservan comportamiento hasta su adaptación aprobada.
4. **Clasificar:** backfill separado, optativo, idempotente y revisable por ID; no asignar todas las áreas como procesos ni todos los recursos como activos. Registrar filas sin correspondencia y resolverlas antes de endurecer restricciones.
5. **Verificar:** mismos IDs, códigos, usuarios, operaciones, tareas, evidencia y rutas privadas previas; sin huérfanos, pérdida de conteos ni alteración de totales. Pruebas sobre copia aislada antes de datos existentes.
6. **Adoptar:** adaptar políticas y consultas por entrega; conservar compatibilidad de permisos/rutas y revisar regresiones de M1–M4 y M9 preliminar.
7. **Endurecer después:** nuevas FK/índices/NOT NULL solo donde la clasificación completa lo permita. La relación proceso–subárea–activo necesita validación transversal, no únicamente FK individuales.
8. **Revertir con conservación:** rollback de aplicación compatible o migración correctiva hacia delante. Un `down()` que borra tablas pobladas no es reversión segura de datos. Restauración de copia solo mediante procedimiento autorizado y verificado; nunca `fresh`, `refresh` o borrado automático.

Dependencias reales a proteger: responsables de actividades son operadores del área de la operación; reservas usan `operacion_id` y `actividad_id`; reprogramaciones validan períodos hijos; cancelación/cierre consulta reservas. No eliminar estas invariantes para introducir procesos, empresas externas o nueva numeración.

## 9. Decisiones y criterio de revisión

La fuente única de decisiones pendientes es D-01–D-12 en [REQUERIMIENTOS_SIGO.md](REQUERIMIENTOS_SIGO.md): organización, permisos, aplicabilidad de activos/plantillas, autorizaciones, economía/cierre, externos/proyectos, tickets, periodicidad, offline, documentos, indicadores y reservas. El plan identifica cuáles condicionan F1 y cuáles solo etapas posteriores.

La aprobación documental de F0 valida estructura, trazabilidad y propuesta de F1. La instrucción posterior autorizó únicamente F1.1, descrita a continuación; no extiende esa autorización a las fases restantes.

## 10. Contrato implementado F1.1

- Migración aditiva `2026_11_29_000001_crear_procesos_y_subareas.php`: `procesos`, `subareas`, `proceso_usuario`. No altera ni puebla tablas anteriores. FK restrictivas para área, responsable, padre y accesos; autor nullable con `nullOnDelete`. No existen rutas de eliminación.
- Código ASCII normalizado a mayúsculas, único globalmente en procesos y dentro de cada proceso para subáreas. Código y padre permanecen fijos; nombres/descripciones sí se editan. No hay máximo artificial de procesos/subáreas; listados paginados a 15.
- Responsabilidad opcional: nuevas asignaciones a supervisores activos, siguiendo el criterio del M2 anterior. Puede conservarse una referencia histórica cuyo usuario o área luego se inactivó; no se ofrece para asignarla a otro registro. Ser responsable no crea acceso ni cambia rol/área de ninguna cuenta.
- `proceso_usuario` conserva una fila única por usuario/proceso, estado y fechas. Administrador concede/revoca consulta con auditoría; revocar conserva la fila y reactivar conserva su fecha de alta. Supervisor, Operador y Auditor solo consultan. El Auditor no hereda acceso global del módulo anterior. Una cuenta inactiva nunca accede, aunque conserve asignaciones.
- El permiso de consulta del proceso incluye nombre/estado del área relacionada, nombre del responsable y sus subáreas; no correos, teléfonos ni directorios de cuentas. El enlace al detalle del área conserva `AreaPolicy`. Administración de accesos solo para Administrador; historial de cambios para Administrador y Auditor autorizado.
- Inactivar el proceso excluye de selección todas sus subáreas sin cambiar sus estados propios. Reactivar no reactiva subáreas desactivadas individualmente. No se crean ni activan subáreas bajo proceso inactivo; sí se conserva consulta/edición histórica. El área administrativa relacionada no gobierna el estado del proceso.
- `visiblePara` incluye historia autorizada; `seleccionablesPara` exige proceso activo y, para subáreas, estado propio activo y pertenencia al padre. Es el contrato para futuros formularios: F1.1 no modifica las altas de operaciones anteriores ni implementa el recorrido dinámico.
- Altas, edición, estados y accesos se confirman junto con auditoría en transacción. La bitácora guarda campos cambiados e identificadores/estados permitidos, sin copiar nombres, descripciones ni credenciales. Las acciones revalidan permisos/referencias, además de Form Requests y rutas anidadas con bindings restringidos.
- `down()` demuestra reversibilidad estructural en memoria, pero borra datos nuevos. No usarlo como recuperación de información en una base poblada. Percona MySQL 8.4 sigue pendiente de verificación aislada; no se accedió a ese motor.

## 11. Contrato implementado F1.2 (nuevo M3)

- Migración aditiva `2026_11_30_000001_crear_tipos_activo_y_activos.php`: `tipos_activo`, `proceso_tipo_activo` y `activos`. No altera procesos, subáreas, operaciones ni recursos/reservas (M9). FK restrictivas a tipo, proceso, subárea y responsable; autor nullable con `nullOnDelete`. Sin rutas de eliminación.
- **Tipo de activo:** catálogo configurable (código permanente, nombre, descripción, estado). Lo administra y consulta solo el Administrador. Inactivo: los activos lo conservan; no se ofrece para nuevas altas ni puede habilitarse en procesos.
- **Aplicabilidad** (`proceso_tipo_activo`, confirmada por el usuario para F1.2): fila única por proceso/tipo con estado. Solo los tipos habilitados en el proceso se aceptan para un activo nuevo, o al cambiar el tipo o el proceso de uno existente. Retirar desactiva la fila sin borrarla y solo se permite si ningún activo, habilitado o inactivo, usa esa combinación proceso–tipo; en otro caso se rechaza sin cambios. Crear/editar un activo y retirar la aplicabilidad bloquean proceso → tipo → relación en el mismo orden, y sus comprobaciones cruzadas son lecturas con bloqueo (`FOR UPDATE`), para que en InnoDB REPEATABLE READ no decidan sobre una instantánea anterior.
- **Activo individual:** código/TAG único y permanente, nombre, un tipo, un proceso obligatorio, cero o una subárea del mismo proceso, ubicación, marca, modelo y serie opcionales, descripción, especificaciones (texto libre), estado técnico, habilitación administrativa, fecha de adquisición/puesta en servicio no futura y responsable opcional (supervisor activo, sin acceso implícito).
- **Coherencia:** `GuardarActivo` revalida con filas bloqueadas que la subárea pertenezca al proceso (también ante IDs manipulados), que proceso/subárea estén activos y que el tipo esté activo y habilitado. Las referencias que el activo ya tenía pueden conservarse aunque luego se inactiven; no pueden asignarse de nuevo. No hay FK compuesta subárea–proceso para no alterar `subareas`; la regla es de aplicación. Orden de bloqueo: activo → proceso(s) por id → subárea → tipo → responsable; la aplicabilidad bloquea proceso → tipo.
- **Estados:** `estado_tecnico` (operativo, en mantenimiento, averiado, fuera de servicio) es independiente de `activo`. Desactivar no cambia el estado técnico. `Activo::seleccionablesPara` (contrato para correctivos, órdenes y tickets futuros) exige activo habilitado, proceso seleccionable y subárea activa si la tiene; **no filtra por estado técnico**, de modo que un equipo averiado sigue disponible para un correctivo. Reactivar un activo exige proceso y subárea activos.
- **Alcance:** `Activo::visiblePara` delega en el proceso: Administrador ve todo; Supervisor, Operador y Auditor solo activos de procesos con asignación explícita activa. Responsable, área o rol no conceden acceso. Historial de cambios: Administrador y Auditor autorizado. Auditoría de altas, ediciones, estado técnico, habilitación y aplicabilidad; ubicación, marca, modelo, serie, descripción y especificaciones solo como nombre de campo.
- **Ficha preparada:** la sección «Expediente técnico» declara que aún no existen mantenimientos, tickets, documentos, lecturas ni costos; no simula datos.

### Vínculo con recursos reservables (M9) — propuesta original; implementado en M9.1 (ver § 30)

`recursos` (preliminar) ya tiene `marca_modelo`, `numero_serie`, `ubicacion` y área propias; duplicarlas en `activos` produciría dos fichas físicas inconsistentes (RF-020). Propuesta para revisar con D-12, sin migración en F1.2:

1. Columna nueva `recursos.activo_id` nullable, FK restrictiva y **única**, permitida solo para recursos `individual`; un recurso por cantidad no representa un equipo único.
2. Al vincular, la ficha física (serie, marca/modelo, ubicación) se lee del activo; los campos del recurso quedarían como históricos o se retirarían tras un backfill revisado por ID. No se generan activos automáticamente desde recursos.
3. Reglas por aprobar antes de implementar: si el estado técnico del activo (averiado, fuera de servicio, inactivo) bloquea nuevas reservas y entregas como hoy lo hace el estado del recurso; si el alcance por área de M9 se sustituye por el alcance por proceso; y cómo convivirá «en mantenimiento» de ambos módulos. Hasta entonces M9 conserva sus reglas sin cambios.

## 12. Contrato implementado F1.3 (catálogo M4), pendiente de validación

- Migración aditiva `2026_12_01_000001_crear_catalogo_actividades.php`: `catalogo_actividades` (identidad: código único y permanente, estado, autor), `versiones_catalogo_actividad` (contenido inmutable numerado), `criterios_version_actividad` (criterios ordenados por versión) y `aplicaciones_catalogo` (reglas de aplicabilidad). FK restrictivas; autor nullable con `nullOnDelete`. No altera `operaciones`, `actividades`, `tareas`, `actividad_notas`, `evidencias`, procesos, activos ni M9. Sin rutas de eliminación.
- **Plantilla ≠ actividad ejecutada.** La plantilla define qué se hace, cómo comprobarlo, qué evidencia se espera y cada cuánto; `actividades` sigue registrando trabajo real de M5.
- **Versiones.** Editar publica la versión N+1 con nombre, descripción, objetivo, indicaciones, evidencia, periodicidad y criterios; las anteriores no se modifican. Guardar sin cambios no crea versión. La edición envía `version_base`: si otra persona publicó antes, se rechaza (sin sobrescribir). La identidad bloqueada (`FOR UPDATE`) serializa versiones, estado y reglas de una plantilla. Una plantilla inactiva no se edita ni publica versiones (el formulario redirige a la ficha y la acción rechaza también solicitudes manipuladas, sin evento de auditoría); se consulta con sus versiones e historial, y tras reactivarla continúa la numeración correlativa.
- **Vínculo futuro con la ejecución (no implementado).** Una actividad o plan creados desde el catálogo guardarán `version_catalogo_actividad_id` y copiarán los criterios de esa versión a su propio registro (p. ej. criterios de la actividad con resultado cumplido/no cumplido), de modo que publicar otra versión no cambie trabajos ya creados. Los criterios de plantilla no son tareas: las tareas siguen siendo pasos ejecutados.
- **Evidencia.** Indicador `evidencia_requerida` y detalle textual opcional (≤ 500). No se crean tipos rígidos (foto, firma, lectura) hasta definir D-10.
- **Criterios estructurados.** Filas ordenadas con descripción (≤ 500, sin repetir) y obligatoriedad; de 1 a 30 por versión. Extensión prevista sin romper datos: tipo de verificación y valores de referencia/unidad en columnas nuevas nullable, cuando M5/M6 los necesiten.

### Periodicidad (sin texto ambiguo)

Columnas en la versión: `periodicidad` (`bajo_demanda`, `tiempo`, `uso`, `tiempo_y_uso`), `tiempo_intervalo` + `tiempo_unidad` (`dias`, `semanas`, `meses`, `anios`), `uso_intervalo` + `uso_unidad` (`horas_funcionamiento`) y `combinacion`. Intervalos enteros positivos con máximo por unidad (3.660 días, 520 semanas, 120 meses, 10 años, 1.000.000 h). Los campos que no corresponden al tipo elegido se anulan en servidor. «Bimensual» o «trimestral» se expresan como «cada 2/3 meses». Meses y años se calcularán sobre calendario real cuando exista el motor (M6).

**Combinación tiempo + uso (D-08).** El sistema **no asume** un significado: `combinacion` es obligatoria y sin valor por defecto. `lo_que_ocurra_primero`: un único vencimiento que se reinicia al ejecutarse por cualquiera de los dos criterios. `independientes`: dos vencimientos separados, cada uno con su propio reinicio. La regla por uso queda almacenada pero no se evalúa: SIGO no registra lecturas de horómetro (RF-019) y no inventa valores. No hay generación de órdenes, ocurrencias ni fechas próximas.

### Aplicabilidad y combinación de reglas

- Niveles: proceso completo, subárea, tipo de activo (en un proceso) y activo individual. `clave_alcance` (`proceso:P`, `subarea:S`, `tipo:P:T`, `activo:A`) es única por plantilla, portable a SQLite y MySQL (los NULL no participan en índices únicos). Retirar desactiva la fila; volver a agregar o reactivar reutiliza la misma fila.
- Altas y reactivaciones revalidan con filas bloqueadas: plantilla activa; proceso activo; subárea activa del proceso; tipo activo **con `proceso_tipo_activo` vigente**; activo habilitado del proceso con subárea activa. IDs ajenos o manipulados se rechazan. Orden de bloqueo: plantilla → activo → proceso → subárea → tipo → relación tipo–proceso → regla.
- **Combinación acumulativa, sin duplicados** (`ActividadesAplicables`, contrato para F1.4): en un proceso aplican sus reglas de proceso; con subárea, además las de esa subárea; con activo, además las de su tipo (solo si el tipo sigue habilitado en el proceso) y las del propio activo, tomando la subárea del activo. Una regla específica no reemplaza ni oculta la general, y cada plantilla aparece una vez (EXISTS). Las reglas de proceso o subárea no exigen activo. Nada se asigna a todos los equipos sin regla explícita. Contextos incoherentes, inactivos o fuera de alcance devuelven vacío. Excluir una plantilla general para un equipo concreto queda fuera de F1.3.
- **Integridad cruzada con F1.2.** No se retira un tipo de un proceso mientras haya reglas vigentes de tipo para esa combinación; un activo con reglas propias vigentes no cambia de proceso hasta retirarlas. Ambos bloqueos usan lecturas `FOR UPDATE` en el orden de F1.2.
- **Cambios de configuración (regla 10).** F1.3 no tiene planes ni trabajos que dependan del catálogo. Política propuesta para M6/M5: un plan o trabajo guarda la versión y una copia de sus criterios al crearse; retirar reglas, desactivar plantillas o publicar versiones solo afecta selecciones nuevas, y M6 deberá mostrar los planes afectados y pedir confirmación explícita antes de cambiarlos.

### Acceso

Permisos `catalogo.consultar` (cuatro roles) y `catalogo.administrar` (solo Administrador). Supervisor y Operador ven plantillas con alguna regla **vigente** en un proceso asignado explícitamente; el Auditor también ve las retiradas de sus procesos como historia. En la ficha, los lectores solo ven las reglas de sus procesos. Historial de auditoría: Administrador y Auditor. La auditoría registra acción, campos, versión, periodicidad estructurada, número de criterios e IDs de la regla; nunca nombres, descripciones, indicaciones, evidencia ni textos de criterios.

## 13. Contrato implementado F1.4 (navegación «¿Qué va a trabajar hoy?»), pendiente de validación

Pantalla de navegación (no es M0 ni un duodécimo módulo) en `/despacho`, destino tras iniciar sesión y primera opción del menú («Inicio»). Ruta protegida por `can:viewAny,Proceso` (los cuatro roles). **No crea tablas ni escribe datos de negocio ni auditoría.**

- **Estado:** los IDs elegidos (y la descripción libre) se guardan solo en la sesión del usuario (`despacho.contexto`), con patrón POST → redirección → GET. Subárea y activo usan `0` para «sin». Cada GET revalida el contexto completo con `ContextoDespacho::resolver`; un elemento ajeno, inactivo o incoherente se descarta junto con lo posterior y se muestra un aviso genérico sin nombres.
- **Cadena de validación:** proceso con `Proceso::seleccionablesPara` (activo y con asignación explícita vigente; Administrador todos) → subárea con `Subarea::seleccionablesPara` o «directamente sobre el proceso»; si el proceso no tiene subáreas activas el paso se omite → activo con `Activo::seleccionablesPara` (habilitado, de la subárea elegida o de cualquiera si se eligió «sin subárea»; incluye averiados) o «sin activo» → actividad con `ActividadesAplicables::seleccionables` (activas, reglas vigentes acumuladas, sin duplicados) o descripción de 5–500 caracteres → acción.
- **Herencia de subárea:** si se elige un activo sin haber elegido subárea, la subárea del activo fija el contexto efectivo (aplican también las reglas de esa subárea) y se indica «Tomada del activo seleccionado».
- **Reinicios dependientes:** cambiar un paso borra todos los posteriores; repetir el mismo valor los conserva. Enviar un paso no alcanzado, campos de otro paso o una plantilla junto con descripción se rechaza (`SeleccionDespachoSolicitud`).
- **Acciones:** solo enlaces de consulta a pantallas existentes, cada uno condicionado por la misma Policy que su ruta (`view` de proceso, subárea, activo y plantilla; `verHistorial` de activo y proceso para Administrador y Auditor). Planificar preventivo, registrar correctivo, reportar ticket, crear proyecto e historial técnico completo se muestran deshabilitados como «Próximamente», sin destino ni formulario. Desde M5.2, «Crear orden de trabajo» abre el formulario de alta precargado para quien puede crear órdenes (§15).
- **Sin persistencia del trabajo libre:** la descripción no se guarda en base de datos; cuando exista M5/M8 se trasladará al formulario correspondiente (RF-034).

## 14. Contrato implementado M5.1 (estructura de órdenes de trabajo), pendiente de validación

`operaciones` es la entidad de órdenes de trabajo; no existe una tabla `ordenes`. Migración aditiva `2026_12_02_000001` (sin NOT NULL ni cambios de datos):

- **Contexto de la orden:** `operaciones.proceso_id`, `subarea_id` y `activo_id` anulables (los registros anteriores quedan sin contexto). Cada columna tiene clave simple y, además, claves compuestas `(subarea_id, proceso_id) → subareas(id, proceso_id)` y `(activo_id, proceso_id) → activos(id, proceso_id)` hacia índices UNIQUE completos (requisito de MySQL 8.4): la base rechaza subáreas o activos de otro proceso, y un activo con órdenes no puede moverse de proceso (GuardarActivo lo explica antes de llegar a la base). Las compuestas usan MATCH SIMPLE en SQLite y MySQL: con una columna NULL no se evalúan, de modo que «subárea o activo sin proceso» lo impide la aplicación, no la base.
- **Reglas (`ResolverContextoOperacion`, con filas bloqueadas activo → proceso → subárea):** subárea y activo exigen proceso; el activo aporta su subárea (si se indica otra, o una subárea para un activo sin subárea, se rechaza); lo que se asigna de nuevo debe estar vigente y el proceso al alcance del actor (`Proceso::seleccionablesPara`); lo ya asignado se conserva aunque luego se desactive. Un contexto fijado solo cambia en borrador y sin actividades del catálogo; una orden anterior sin contexto puede recibirlo mientras no esté terminada. El formulario actual no envía contexto: editar lo conserva.
- **Actividad ↔ catálogo:** `actividades.catalogo_actividad_id` y `version_catalogo_actividad_id` anulables, con clave compuesta `(version, plantilla) → versiones_catalogo_actividad(id, catalogo_actividad_id)`. `ResolverPlantillaActividad` exige orden con proceso y plantilla aplicable (`ActividadesAplicables`) y fija en el servidor la versión vigente; la versión no se acepta del formulario y el modelo `Actividad` rechaza cambiar plantilla o versión tras crearla. Versiones y criterios rechazan modificación y borrado por Eloquent, y la base impide borrarlos si se referencian: publicar una versión nueva no altera actividades existentes. Límite: una actualización directa por Query Builder o SQL no pasa por esos eventos; la aplicación no la usa.
- **Sin cambios de alcance ni de interfaz:** la visibilidad de las operaciones sigue siendo por área/supervisión/asignación; la auditoría añade solo los identificadores del contexto y de la plantilla/versión. (M5.2 modifica ambos puntos: ver §15.)

## 15. Contrato implementado M5.2 (creación de órdenes desde el despacho y el formulario), pendiente de validación

- **Despacho → orden:** en el paso de acción, «Crear orden de trabajo» aparece en «Registrar» solo si `OperacionPolicy::create` lo autoriza; para el resto no se muestra (ya no figura en «Próximamente»). Enlaza a `GET /operaciones/crear?desde=despacho`, que relee el contexto de la sesión (`ContextoDespacho::SESION`) y lo revalida con `ContextoDespacho::resolver`; la URL no lleva IDs y los parámetros añadidos se ignoran. Precarga proceso, subárea efectiva y activo; el área solo si el proceso la tiene y la cuenta la gestiona; con plantilla, nombre y objetivo de su versión vigente; con descripción libre, solo «Descripción y alcance». Nada se crea hasta confirmar el formulario, y `CrearOperacion` vuelve a validar el contexto con filas bloqueadas.
- **Plantilla del despacho:** viaja como `plantilla_sugerida`, que no se guarda en la orden. Tras crearla, si la cuenta puede registrar actividades en ella, se redirige a `actividades.create?operacion=…&plantilla=…`. Ese formulario solo preselecciona plantillas de `ActividadesAplicables` para el contexto de la orden y muestra sus criterios como referencia; los criterios no se convierten en tareas. `ResolverPlantillaActividad` fija la versión vigente al guardar. Si se publicó otra versión entre mostrar y guardar, se registra la nueva.
- **Formulario de operaciones:** sección «Contexto de trabajo (opcional)» con proceso, subárea y activo. Las opciones salen de `OpcionesContextoOrden`, con los mismos contratos que el despacho; en edición incluyen lo ya asignado aunque se haya desactivado. El filtrado y el reinicio de selecciones dependientes en el navegador son ayudas visuales. El contexto solo se edita mientras `ResolverContextoOperacion` lo permite; si no, se muestra fijo y el formulario no envía esos campos.
- **Alcance por proceso (restringe, nunca amplía):**
  - En órdenes con proceso, el Supervisor necesita además asignación vigente a ese proceso para consultar y gestionar (`Operacion::procesoAlAlcance`, `scopeConProcesoAlAlcance`, Policies de operaciones y actividades, listados y operaciones reservables). La asignación cuenta aunque el proceso esté inactivo, para conservar el historial.
  - Las órdenes sin proceso conservan el alcance anterior.
  - Administrador sin cambios. Auditor mantiene la consulta global de operaciones, pero la ficha solo muestra el contexto si puede consultar el proceso. El Operador mantiene el acceso por sus actividades. *(C-02: la consulta global del Auditor es comportamiento provisional del código y contradice D-02; el alcance funcional acordado es exclusivamente por procesos asignados, ver `DECISIONES_D01_D02_D09.md` §2.2.)*
  - Coherencia de asignaciones:
    - el supervisor a cargo de una orden con proceso debe tener asignado ese proceso, al crearla o al cambiar el supervisor o el proceso;
    - el responsable de una actividad también debe tenerlo asignado;
    - una reserva solo se vincula a una orden con proceso al alcance de quien la crea, y el mensaje de rechazo no revela la orden.
- **Ficha e historial:** la orden muestra proceso, subárea y activo, con marcas de inactivo o inhabilitado, enlazados según la Policy de cada uno. Cada actividad muestra la plantilla y su versión. El detalle de la actividad muestra la versión histórica y sus criterios.
- **Reenvíos:** migración aditiva `2026_12_09_000001`, `token_envio` anulable y único en `operaciones` y `actividades`. Los formularios de alta llevan un UUID generado por el servidor. `RegistrarEnvioUnico` devuelve el registro ya creado ante un reenvío y resuelve la carrera de dos envíos simultáneos con el índice único. Un identificador de otra cuenta se rechaza sin revelar nada. No es dato de negocio ni se audita. Sin identificador, el alta se comporta como antes.
- **Fuera de alcance:** aprobaciones presupuestarias, recepción conforme y cierre financiero (M5.3/M5.4), mantenimientos y tickets.

## 16. Contrato implementado M5.3 (planificación y autorización de órdenes), pendiente de validación

- **Estados separados:** el estado operativo (`operaciones.estado`) no cambia y no gana valores nuevos. El estado de autorización (`EstadoAutorizacion`) se deriva y no se guarda. Sale de la última solicitud técnica (`solicitudes_autorizacion`) y de la huella del alcance vigente:
  - sin solicitudes: `sin_solicitar`, o `sin_control` si la orden ya estaba en ejecución, revisión o finalizada antes de M5.3;
  - `pendiente`, `aprobada`, `devuelta`, `rechazada`;
  - `desactualizada` cuando una solicitud pendiente o aprobada no coincide con la huella actual.
- **Alcance autorizable (propuesta D-04):** la huella SHA-256 cubre:
  - de la orden: nombre, objetivo, descripción, área, supervisor, proceso, subárea, activo y período;
  - de sus actividades no canceladas: nombre, descripción, responsable, período y versión del catálogo.

  Prioridad, estados, avance, tareas y reservas no forman parte de la huella. Las reservas se copian en `alcance.recursos` solo como recursos previstos informativos. Cada solicitud guarda la copia del alcance y su huella.
- **Planificación (`VerificarPlanificacion`):** para enviar, la orden debe estar planificada, en ejecución o en revisión y cumplir todo esto:
  - período coherente;
  - área, proceso, subárea y activo habilitados;
  - supervisor activo, a cargo del área y con el proceso asignado;
  - al menos una actividad vigente dentro del período, con responsable que sea operador activo del área y con el proceso asignado.

  Modalidad (D-06) y costo estimado (D-04/D-05) no se piden ni se guardan: no hay modelo financiero vigente y M10 no debe duplicarse.
- **Solicitud (`SolicitarAutorizacion`):** quien gestiona la orden (Administrador, o Supervisor del área con acceso al proceso) envía la solicitud con observaciones opcionales. La numeración es por orden y tipo, con índice único. El sistema no deja solicitar:
  - con una solicitud pendiente vigente;
  - con la autorización vigente ya aprobada;
  - en órdenes `sin_control`;
  - tras un rechazo, si el alcance no cambió.

  Una solicitud pendiente desactualizada pasa a `sustituida`. El reenvío guarda `reenvio_de_id`. El tipo `presupuestaria` está definido, pero `TipoAutorizacion::habilitada()` lo rechaza hasta D-04/D-05.
- **Decisión (`DecidirAutorizacion`):** aprobar, devolver o rechazar. Devolver y rechazar exigen motivo. La solicitud se busca dentro de su orden: un ID ajeno responde 404. Solo se decide la última solicitud pendiente y vigente, una sola vez. Se guardan actor, fecha, resultado y motivo.
- **Aprobadores:** «aprobador técnico» es una capacidad, no un rol (§7). Decidir exige todo a la vez:
  - el permiso `operaciones.autorizar` (solo Supervisor; el Administrador no aprueba);
  - una designación vigente en `aprobadores_area`, hecha por el Administrador;
  - seguir supervisando el área;
  - tener acceso al proceso de la orden;
  - no ser el supervisor a cargo ni responsable de sus actividades;
  - no haber enviado esa solicitud.

  El Auditor solo consulta. Retirar a un supervisor del área (edición, cambio de rol o desactivación) revoca su designación. Ninguna excepción a la separación de funciones está definida.
- **Bloqueo de ejecución (servidor):**
  - `planificada → en_ejecucion` exige `aprobada`;
  - reanudar, enviar a revisión, finalizar, registrar avance, iniciar actividades, completar tareas y entregar recursos exigen `aprobada` o `sin_control`.

  Así, un cambio de alcance después de aprobar bloquea continuar hasta reautorizar. Ninguna política declara órdenes exentas (D-04): toda orden nueva requiere autorización técnica. Las órdenes planificadas antes de M5.3 también la requieren para iniciar.
- **Concurrencia:** la orden se bloquea con `lockForUpdate` (serializa en InnoDB). Además, la decisión es una escritura condicional (`estado = pendiente` y sin decisor): aunque el motor no bloquee filas, una solicitud solo se decide una vez. Dos envíos simultáneos con el mismo número chocan con el índice único y el segundo recibe un error de validación. Si el motor señala un conflicto de concurrencia al decidir («database is locked» en SQLite con transacciones DEFERRED, interbloqueo o espera de bloqueo en InnoDB, SQLSTATE 40001), la transacción se revierte y quien pierde recibe un mensaje controlado («Esta solicitud ya fue procesada o está siendo modificada…»). Cualquier otro error de base de datos se propaga sin ocultarse. Validado con dos procesos sobre SQLite temporal; falta una prueba real en Percona.
- **Huella independiente de la carga:** `AutorizacionOrden::alcance` y `VerificarPlanificacion` releen sus datos y no reutilizan relaciones cargadas con un subconjunto de columnas (la ficha de actividad o la de la orden).
- **No bloqueado:** notas y evidencias (documentación, permitidas antes de M5.3 también en borrador), crear o editar tareas, liberar recursos y cancelar.
- **Decisión pendiente D-04:** cancelar una actividad vigente modifica el alcance y exige reautorizar para seguir.- **Auditoría:** `operacion.autorizacion_solicitada` / `_decidida` y `area.aprobador_designado` / `_revocado`, con IDs, número, tipo y estados. Observaciones y motivos quedan en la solicitud, no en la bitácora.
- **Migración:** `2026_12_16_000001` solo crea `aprobadores_area` y `solicitudes_autorizacion`. `down()` se niega a borrar si contienen filas.
- **Fuera de alcance:** autorización presupuestaria, montos, moneda y umbrales, modalidad, recepción conforme y cierres técnico y financiero.

## 17. Contrato implementado M6.1 (planes de mantenimiento preventivo), pendiente de validación

- **Modelo (`planes_mantenimiento`, `PlanMantenimiento`):** código permanente único, nombre, descripción opcional, proceso obligatorio, subárea y activo opcionales, plantilla del catálogo con su versión fijada, responsable, periodicidad estructurada (mismas columnas y enums que F1.3), fecha de inicio, próxima fecha y estado activo/inactivo (inactivo por defecto). No es una segunda tabla de órdenes: M6.1 no genera órdenes, actividades ni ocurrencias.
- **Coherencia en la base:** claves foráneas compuestas (subárea, proceso), (activo, proceso) y (versión, plantilla) sobre los índices únicos de 2026_12_02, más claves simples. Ninguna referencia se borra en cascada: plantillas, versiones, procesos, activos y cuentas con planes no pueden eliminarse. `down()` se niega si hay planes.
- **Alcance:** proceso, subárea del proceso o activo individual. Con activo, la subárea es la del activo; una subárea distinta se rechaza. La plantilla debe tener una regla vigente que alcance ese contexto (`ActividadesAplicables::reglasVigentes`, incluida la relación tipo–proceso).
- **Versión fijada:** al crear se fija la versión vigente; las versiones son inmutables, por lo que los criterios no se copian. Al editar se conserva salvo que cambie la plantilla o se pida expresamente la vigente (`actualizar_version`). La ficha avisa cuando hay una versión más reciente.
- **Periodicidad (`CalendarioPreventivo`):** la del plan puede diferir de la sugerida por la plantilla.
  - Admitida para planes activos: por tiempo, cada N días, semanas, meses o años (máximos de F1.3), calculada con calendario real desde la base (inicio + k·N), sin días fijos de 30/365 ni acumulación.
  - Se guarda, pero no se activa: por uso y combinada (no hay lecturas de horómetro, RF-054; reglas en D-08); meses o años desde un día 29–31 (qué fecha corresponde es D-08); próxima fecha anterior a hoy (recuperación de omitidos, D-08). Con la próxima fecha vencida, la ficha no muestra fechas previstas, para no presentar mantenimientos retroactivos. Estos bloqueos siguen hasta resolver D-08.
  - Rechazada: bajo demanda; kilómetros (no es una unidad definida).
  - En M6.1 la próxima fecha es la fecha de inicio (solo por tiempo). La ficha muestra cuatro fechas previstas solo como consulta.
- **Vigencia (`VigenciaPlan`):** activar, o guardar un plan activo, exige proceso, subárea y activo vigentes y coherentes, plantilla activa y aplicable, responsable autorizado y periodicidad admisible. Desactivar siempre es posible. Si una referencia se desactiva después, el plan no se reescribe: la ficha muestra que no podrá programarse y M6.2 debe volver a comprobarlo al generar.
- **Referencias históricas:** una referencia nueva o cambiada debe estar vigente. Un plan inactivo puede conservar la que ya tenía aunque se haya desactivado.
- **Responsable del plan (confirmado en la revisión de M6.1):** cuenta activa, rol Supervisor u Operador y asignación vigente en `proceso_usuario` al proceso del plan. Administrador y Auditor no son responsables. Ser responsable no concede acceso adicional.
  - **Coordina, no ejecuta:** el responsable del plan no pasa a ser automáticamente responsable de las actividades que M6.2 genere.
  - **Ejecutores en M6.2:** cada actividad generada necesitará un Operador activo del área de la orden con el proceso asignado (`VerificarPlanificacion::responsableValido`, M5.3). Sin ese Operador, la orden no podrá enviarse a autorización ni iniciarse. Un Supervisor responsable del plan nunca se copia como ejecutor.
- **Planes sin activo individual:** un plan de proceso o subárea describe un alcance, no una lista de equipos. M6.1 no genera órdenes en ningún caso, y M6.2 no deberá expandir automáticamente un plan así a una orden por cada activo del alcance. Cómo se materializa cada ocurrencia (una orden para el alcance completo u otra opción) es una decisión de M6.2 que debe aprobarse antes de implementarla.
- **Permisos (provisionales, iguales al alcance de órdenes):**
  - `mantenimiento.consultar`: los cuatro roles, solo planes de procesos visibles (Administrador todos; los demás con asignación vigente).
  - `mantenimiento.gestionar`: Administrador en todos los procesos; Supervisor en procesos asignados cuya área tiene a cargo. Operador y Auditor solo consultan.
  - Historial: quien gestiona y el Auditor con acceso. No hay eliminación: sin ruta DELETE.
- **Auditoría:** `plan_mantenimiento.creado`, `.actualizado`, `.activado` y `.desactivado`, con IDs, periodicidad, fechas y versión antes y después. Nombre y descripción nunca se copian.
- **Órdenes existentes:** editar un plan no toca `operaciones` ni `actividades`. Todavía no existe ningún vínculo entre planes y órdenes.
- **Pendiente para M6.2** (lo implementado y lo que sigue abierto se detalla en la §18; las afirmaciones «M6.1 no genera órdenes» de esta sección describen M6.1):
  - ocurrencias idempotentes con vínculo único a la orden, generadas desde M5 sin otro motor de agenda;
  - avance de `proxima_fecha` y decisión D-08 (días 29–31, omitidos y reprogramación);
  - planes por uso cuando existan lecturas;
  - revalidar vigencia y permisos al generar, y exigir un Operador ejecutor válido por actividad (M5.3);
  - decidir la materialización de planes sin activo individual, sin expansión masiva automática;
  - copiar la versión fijada del plan a la actividad generada, sin cambios retroactivos en órdenes ya creadas;
  - avisar de planes afectados al retirar reglas o desactivar referencias;
  - ratificar responsables y permisos.

## 18. Contrato implementado M6.2 (programación automática de mantenimiento), pendiente de validación

M6.2 genera órdenes preventivas M5 en **borrador** desde los planes M6.1. Reutiliza `operaciones` → `actividades`; no existe un segundo sistema de órdenes ni de agenda.

- **Ocurrencia (`ocurrencias_mantenimiento`, `OcurrenciaMantenimiento`):** plan, fecha programada (fecha civil), estado, orden vinculada, versión usada, motivos (claves estables, sin texto libre), origen, lote, intentos, primer/último intento, fecha de generación y revisión (quién, cuándo, motivo).
  - Únicos en la base: (`plan_mantenimiento_id`, `fecha_programada`) y `operacion_id`. Claves foráneas sin cascada: ni el plan ni la orden se borran con ocurrencias.
  - Estados (`EstadoOcurrencia`): `generada` y `omitida` (resueltas, definen la siguiente fecha); `bloqueada` y `fallida` (se reintentan); `vencida` (pendiente de revisión, nunca retroactiva); `descartada` (un cambio del plan sacó la fecha de su serie).
- **Configuración de generación en el plan** (columnas nuevas, opcionales): `supervisor_id`, `ejecutor_id`, `prioridad`, `plazo_dias`. No se deducen ni se inventan.
  - Área de la orden: la del proceso (debe existir y estar activa). Supervisor: Supervisor activo que tiene a cargo esa área y está asignado al proceso. Ejecutor: Operador activo del área del proceso y asignado (regla M5.3). Se validan al guardar y otra vez al generar.
  - Falta cualquiera: la ocurrencia queda `bloqueada` con motivos, sin orden y sin avanzar la fecha. La ficha muestra «Configuración faltante».
- **Generación (`GenerarOcurrencia`, una transacción por ocurrencia):** bloquea el plan; revalida proceso, subárea, activo, plantilla, versión fijada (perteneciente a la plantilla), aplicabilidad y responsables; crea la orden (`creado_por_id` nulo, transición y auditoría sin actor, «Programador automático (sistema)») y una actividad con la versión **fijada en el plan**, su nombre y descripción, y el ejecutor como responsable; vincula la ocurrencia y avanza `proxima_fecha` a la siguiente de la serie.
  - Nunca crea solicitudes de autorización: la orden queda «sin solicitar» y sigue el flujo M5.3/M5.4. No se habilita el cierre definitivo.
  - Plan sin activo individual: **una** orden por ocurrencia para el alcance (proceso/subárea), sin expansión por activo.
  - Editar el plan no modifica órdenes ni actividades ya generadas. La próxima fecha se recalcula como la primera de la nueva serie posterior a la última ocurrencia resuelta; las bloqueadas/fallidas fuera de la nueva serie pasan a `descartada` con auditoría.
- **Idempotencia y concurrencia:** no depende solo de `lockForUpdate`.
  1. Los índices únicos rechazan una segunda ocurrencia u orden para la misma fecha (la violación se trata como `existente`).
  2. Reclamo condicional de la fila (estado no resuelto y sin orden).
  3. Avance condicional del plan (`WHERE proxima_fecha = valor leído`); si otro proceso lo cambió, `ConflictoProgramacion` revierte toda la transacción: no quedan órdenes huérfanas.
  4. Errores de concurrencia del motor se cuentan como error controlado; cualquier otro error revierte, registra la ocurrencia como `fallida` en una transacción aparte y se reintenta en la siguiente ejecución.
- **D-08 provisional (pendiente de ratificación institucional):**
  - Solo periodicidad por tiempo con fechas inequívocas (inicio + k·N, calendario real). Mensual/anual desde los días 29–31 sigue bloqueada al guardar; uso y combinada se guardan pero no se programan.
  - Ventana de anticipación de 14 días y máximo de 31 ocurrencias por plan y ejecución (`config/mantenimiento.php`, valores fijos sin variables de entorno).
  - Sin generación retroactiva: una fecha anterior a hoy queda `vencida`, sin orden y sin avanzar. Solo un gestor del plan la resuelve con «Omitir con motivo» (10–500 caracteres; el motivo no se copia a la bitácora). También puede omitirse una bloqueada o fallida. Nunca se salta ni se adelanta una fecha en silencio.
- **Comando y Scheduler:** `php artisan sigo:programar-mantenimiento [--plan=ID ...]` es manual y muestra planes examinados, generadas, existentes, bloqueadas, vencidas y errores controlados (código de salida de fallo si hay errores). El log solo contiene contadores, fecha y lote. `routes/console.php` registra la tarea diaria a las 05:30 (`Operacion::ZONA`) con `withoutOverlapping()`, condicionada a `mantenimiento.programacion_automatica`, que es `false`: no se ha activado cron ni Scheduler en ningún servidor.
- **Interfaz y permisos:** la ficha del plan muestra configuración, próxima fecha, faltantes, avisos de vencidas, ocurrencias paginadas e historial de programación; el listado cuenta vencidas. El enlace a la orden solo aparece si el usuario puede verla (`OperacionPolicy::view`); si no, «Orden fuera de tu alcance». La orden muestra su origen preventivo con enlace al plan solo si puede verse. Omitir exige `mantenimiento.gestionar` sobre el plan y la ocurrencia del mismo plan (enlace con alcance).
- **Auditoría:** `plan_mantenimiento.ocurrencia_generada`, `_bloqueada`, `_fallida`, `_vencida`, `_descartada` y `_omitida`, con fecha, estado, orden, motivos, origen y lote. Un reintento con los mismos motivos no duplica el evento.
- **Migración `2027_01_06_000001_programar_mantenimiento_preventivo.php`:** aditiva. `down()` se niega si existen ocurrencias o configuración de generación en algún plan.
- **Pendientes:** ratificar D-08 (días 29–31, ventana, recuperación de vencidas, descarte al editar), los campos de generación y quién puede omitir; planes por uso cuando existan lecturas (RF-019/RF-028); aviso de planes afectados al retirar reglas o desactivar referencias; activar el Scheduler en un servidor solo con autorización separada; validar la concurrencia en Percona (las pruebas usan SQLite y dos procesos locales).

## 19. Contrato implementado M6.3 (intervenciones e historial técnico), pendiente de validación

M6.3 añade el registro técnico de la intervención realizada en una orden M5 y el historial de mantenimiento de cada activo. Reutiliza órdenes, actividades, tareas, evidencias, autorización (M5.3) y recepción (M5.4): no duplica avances ni evidencias ni crea otro flujo de cierre.

- **Modelo:** `intervenciones_mantenimiento` (`IntervencionMantenimiento`) con la versión vigente y `revisiones_intervencion` (`RevisionIntervencion`, inmutable) con cada versión guardada.
  - Contenido: activo intervenido, tipo (`TipoIntervencion`: preventiva, correctiva, inspección), diagnóstico, trabajo realizado, resultado (`ResultadoIntervencion`: resuelta, parcial, sin resolver), inicio y fin reales (UTC; la interfaz usa `Operacion::ZONA`), responsable de ejecución, observaciones, recomendaciones e indisponibilidad en minutos (opcional, nunca estimada).
  - Una intervención por orden (UNIQUE `operacion_id`) y por ocurrencia; revisiones UNIQUE por número. Claves foráneas sin cascada: el registro se conserva aunque se desactiven el activo o el plan, y ni la orden, ni el activo, ni el plan, ni las cuentas implicadas pueden borrarse.
- **Origen fijado por el servidor:** la ocurrencia y el plan se toman de la orden (M6.2); cualquier valor enviado en el formulario se ignora. Con ocurrencia, el tipo es preventivo; con reporte correctivo (M6.4), correctivo; en las órdenes generales, correctiva o inspección.
- **Activo:** si la orden tiene activo, la intervención es de ese activo (otro se rechaza). Si la orden es de proceso o subárea, puede identificar un activo del mismo proceso y subárea, habilitado (o el que ya tenía). Una orden de alcance registra una sola intervención: no se expande por activo.
- **Quién y cuándo (`OperacionPolicy::registrarIntervencion`, `GuardarIntervencion`):**
  - Solo el Operador activo responsable de una actividad vigente, con acceso al proceso. Supervisor, Administrador y Auditor consultan, pero no registran ni corrigen (sin privilegio automático): quien ejecuta registra, el supervisor solicita la recepción y un aprobador distinto la decide.
  - Solo con la orden en ejecución y autorización técnica vigente, comprobadas con la orden bloqueada. En revisión, finalizada o cancelada no hay cambios; tras una recepción devuelta se puede corregir.
  - El responsable de ejecución debe ser responsable de una actividad vigente. No se registran fechas futuras ni un fin anterior al inicio.
- **Correcciones:** exigen motivo (10–500 caracteres), la revisión que se tenía a la vista (escritura condicional) y al menos un cambio. Cada corrección añade una revisión con autor, campos corregidos y motivo; la anterior se conserva. El resultado no cambia el estado técnico del activo.
- **Recepción y separación de funciones:** la revisión vigente se incorpora a `RequisitosOrden::huellaEjecucion` solo cuando existe intervención, de modo que las huellas guardadas de órdenes anteriores siguen siendo válidas. Corregir tras una conformidad exige una nueva recepción. `revisarRecepcion` excluye además a quien registró o corrigió la intervención, aunque ya no sea responsable de la actividad o cambie de rol.
- **Intervención obligatoria en órdenes preventivas (revisión final de M6.3):** `RequisitosOrden::ejecucion` añade el requisito `intervencion` solo a órdenes generadas por una ocurrencia M6.2, con lo que se exige para solicitar la recepción y para el cierre técnico. Se valida en el servidor (`SolicitarRecepcion`, también vía cambio de estado) con la orden bloqueada:
  - existe una intervención de la misma orden y de su ocurrencia, de tipo preventivo;
  - su activo es el de la orden (si la orden fija uno);
  - si la orden no tiene activo (plan de proceso o subárea), la intervención queda ligada a la orden, su proceso y su subárea sin activo individual; si indica uno, debe ser un activo existente de ese proceso y subárea. No se inventa un activo y la intervención sin activo no aparece en el historial de ningún activo;
  - tiene diagnóstico, trabajo realizado, resultado y fechas reales coherentes;
  - su responsable de ejecución sigue siendo responsable de una actividad vigente.
  Cada incumplimiento tiene un mensaje específico. Las órdenes generales de M5 conservan sus cuatro requisitos y el flujo y los estados de M5.4 no cambian; autorización técnica, permisos y evidencias exigidas se siguen comprobando igual.
- **Decisiones provisionales (pendientes de ratificación institucional):** una intervención por orden y, por tanto, por activo intervenido; la preventiva siempre asociada a un plan (ocurrencia M6.2), sin preventivas manuales; registro solo por el Operador autorizado, sin privilegio automático del Administrador; tipos (preventiva, correctiva, inspección) y resultados (resuelta, parcial, sin resolver) actuales; historial de correcciones inmutable.
- **Aislamiento de archivos en pruebas:** `tests/TestCase.php` redirige los discos `local`, `privado` y `public` a una carpeta temporal propia de cada proceso de PHPUnit (fuera del proyecto, eliminada al terminar), aunque una prueba no use `Storage::fake`. El arnés de Playwright hace lo mismo con su carpeta temporal. Ninguna prueba escribe en `storage/app/private`.
- **Historial técnico (`HistorialTecnicoActivo`, ficha del activo):**
  - Incluye planes preventivos del activo (próxima fecha y ocurrencias por revisar) y trabajos pendientes y anteriores, paginados. Cada trabajo muestra la orden, su origen, las fechas previstas y reales, el supervisor, la intervención (tipo, resultado, responsable, diagnóstico, trabajo, indisponibilidad y revisiones), la última recepción técnica y las evidencias.
  - Se listan las órdenes del activo y las de alcance cuya intervención lo identifica. Solo aparecen órdenes visibles para la cuenta (`Operacion::visiblePara`) y evidencias de actividades visibles; la descarga sigue protegida por `ActividadPolicy::view`. Sin predicciones ni indicadores calculados.
- **Auditoría:** `operacion.intervencion_registrada` y `.intervencion_corregida` en la bitácora de la orden, con id, revisión, tipo, resultado, instantes, responsable, minutos y activo. Diagnóstico, trabajo, observaciones, recomendaciones y motivo quedan en la revisión, no en la bitácora.
- **Migración `2027_01_13_000001_crear_intervenciones_mantenimiento.php`:** aditiva. `down()` se niega si existen intervenciones.
- **Pendientes:**
  - ratificar las decisiones provisionales anteriores (en particular, varios activos por orden de alcance y preventivas sin plan);
  - correctivo desde ticket (RF-050, M7), costos (M10) y lecturas (RF-019/RF-054).

## 20. Contrato implementado M6.4 (mantenimiento correctivo), pendiente de validación

M6.4 completa M6 con el mantenimiento correctivo manual. Reutiliza el modelo central de órdenes (M5), sus actividades, autorización técnica (M5.3) y recepción (M5.4), y la intervención técnica y el historial de M6.3. No hay un segundo sistema de órdenes, evidencias ni autorizaciones.

- **Modelo:** `ordenes_correctivas` (`OrdenCorrectiva`), una por orden (UNIQUE `operacion_id`), con:
  - falla reportada, instante del reporte (UTC) y autor (`reportado_por_id`, la cuenta en sesión, nunca del formulario);
  - origen (`OrigenCorrectivo`: hoy solo `manual`) y `ticket_id`, una referencia reservada para M7: sin clave foránea porque la tabla de tickets no existe, y la aplicación nunca la rellena.
  El reporte es inmutable (el modelo impide editarlo o borrarlo); sus claves foráneas no tienen cascada. Una orden es *preventiva* si tiene ocurrencia M6.2, *correctiva* si tiene `OrdenCorrectiva` y *general* en otro caso.
- **Flujo correctivo manual (`RegistrarMantenimientoCorrectivo`, `/mantenimiento/correctivos/registrar`):**
  1. El formulario pide el título y la descripción de la falla, la fecha y hora del reporte (no futura), el proceso (obligatorio), la subárea y el activo afectado (opcionales), el supervisor a cargo, el Operador ejecutor, la prioridad (enum existente) y las fechas previstas (el inicio no puede ser anterior al día del reporte).
  2. En una transacción se crea la orden M5 **en borrador** mediante `CrearOperacion`, con las reglas de área a cargo, supervisor del área y del proceso y el contexto proceso → subárea → activo de `ResolverContextoOperacion`. El área es la del proceso: un proceso sin área no admite correctivos.
  3. Se crea una actividad de diagnóstico y reparación del ejecutor mediante `CrearActividad`, con las reglas de responsable de M5. Después se registra el reporte correctivo. Cualquier rechazo revierte todo.
  4. No se planifica ni se solicita autorización: la orden sigue el flujo de M5.3 completo (planificación, solicitud, decisión del aprobador designado e inicio). Un reenvío del mismo formulario (`token_envio` de la orden) devuelve la orden ya creada.
  5. El despacho F1.4 ofrece «Registrar mantenimiento correctivo», con la misma autorización que crear órdenes. Precarga desde la sesión el proceso, la subárea, el activo y la descripción libre, y el formulario los revalida. El listado de operaciones filtra por origen (preventivo, correctivo, general) y marca el origen en el listado, el detalle y el historial.
- **Diagnóstico y reparación (intervención M6.3):**
  - en una orden correctiva el tipo de intervención es obligatoriamente *correctivo* y se exige la **falla detectada**, un campo nuevo y versionado que puede diferir de la reportada;
  - diagnóstico, trabajo, resultado, fechas reales, ejecutor, observaciones, recomendaciones e indisponibilidad (opcional, nunca estimada) siguen las reglas de M6.3;
  - las evidencias se cargan en la actividad (disco privado);
  - el diagnóstico evoluciona mediante correcciones con motivo y revisiones inmutables;
  - no hay costos ni repuestos.
- **Recepción:** `RequisitosOrden` exige la intervención correctiva válida antes de solicitar la recepción:
  - de la orden, de tipo correctivo y sin ocurrencia;
  - del activo de la orden o de su alcance;
  - con falla detectada, diagnóstico, trabajo, resultado y fechas coherentes;
  - con un ejecutor vigente.
  Las evidencias se exigen como en M5: las que pide el catálogo de cada actividad. Registrar la intervención no declara la orden reparada: la conformidad la decide un aprobador independiente (M5.4) y una devolución reabre la corrección. El cierre definitivo sigue bloqueado por M10. Desde M7.4, el control de incidencias de un correctivo manual sin ticket resulta cumplido (sección 24), y el de uno derivado de un ticket exige el cierre verificado de ese ticket.
- **Diferencias con el preventivo:**

  | | Preventivo (M6.1–M6.2) | Correctivo (M6.4) |
  |---|---|---|
  | Origen de la orden | El programador, desde un plan, sin actor | Un reporte manual de Supervisor o Administrador |
  | Plan y ocurrencia | Plan obligatorio | Sin plan ni ocurrencia |
  | Plantilla de la actividad | Versión fijada del catálogo | Actividad libre, sin plantilla |
  | Tipo de intervención y datos exigidos | Preventiva, sin falla detectada | Correctiva, con falla detectada |

  Comparten la orden M5, la autorización, la recepción, el bloqueo del cierre y el historial del activo.
- **Seguridad:**
  - registran correctivos quienes pueden crear órdenes (`OperacionPolicy::create`: Administrador o Supervisor con área activa), siempre en procesos con área a su cargo y acceso asignado;
  - el Operador y el Auditor no registran: el Operador reportará mediante tickets M7;
  - solo el Operador responsable registra la intervención;
  - la separación entre ejecutor, supervisor solicitante y aprobador es la de M5.3, M5.4 y M6.3;
  - proceso, subárea, activo, supervisor y ejecutor se validan en el servidor con filas bloqueadas, y un ID ajeno no da acceso;
  - la consulta usa el alcance de `Operacion::visiblePara`.
- **Auditoría:** `operacion.correctivo_registrado`, con el id del reporte, el origen, el instante, el autor y la actividad creada, además de `operacion.creada` y `actividad.creada`. Las correcciones registran `falla_detectada` entre los campos corregidos. Los textos de la falla reportada y de la detectada nunca se copian a la bitácora.
- **Historial del activo:** distingue entre preventivo programado (plan y fecha), correctivo (origen, fecha, autor y falla reportada) y orden general. Muestra el estado, la falla detectada, el diagnóstico, el resultado, las fechas, los responsables, las evidencias visibles y la recepción. Un correctivo sin activo individual conserva su alcance de proceso o subárea y no aparece en el historial de ningún activo.
- **Migración `2027_01_20_000001_crear_ordenes_correctivas.php`:** aditiva (tabla nueva y `falla_detectada` en las intervenciones y sus revisiones). `down()` se niega si hay correctivos o fallas detectadas registradas.
- **Dependencias futuras:**
  - M7.3 ya crea el correctivo desde un ticket (RF-050), con origen `ticket` y clave foránea de `ticket_id`; M7.4 verificará incidencias para el cierre;
  - M10 aportará costos, repuestos y cierre financiero;
  - RF-054 aportará las lecturas.
- **Decisiones institucionales pendientes:**
  - si un correctivo exige evidencia aunque el catálogo no la pida;
  - si el Operador puede reportar fallas antes de M7;
  - si el registro debe cambiar el estado técnico del activo (hoy no lo cambia);
  - prioridades y plazos por criticidad;
  - si un mismo reporte puede originar varias órdenes.

## 21. M7.1 — Registro, clasificación y asignación de tickets

M7.1 implementa RF-056 y el tramo de triage y asignación de RF-057. `tickets` es un expediente independiente de M5 y M6: registrar una falla o solicitud **no crea una orden**, una actividad ni un correctivo. El reporte conserva código público `TCK-` + ULID, solicitante y hora del servidor, proceso, subárea y activo opcionales, título y descripción. Su código, contexto y texto original no se editan desde la aplicación. El activo puede estar averiado, pero debe estar administrativamente activo y pertenecer al proceso; si tiene subárea y no se indica otra, el servidor la fija. Las claves compuestas protegen proceso–subárea y proceso–activo también en la base.
El despacho F1.4 ofrece «Reportar ticket» a quien puede registrarlo y precarga el contexto revalidado desde la sesión; confirmar el formulario es la única escritura.

El tipo inicial (`falla` o `solicitud`) procede del reporte y puede corregirse en la clasificación. La prioridad confirmada comienza nula; no hay asignación ni prioridad inventada. Secuencia: `pendiente_clasificacion` → clasificación con prioridad → `pendiente_asignacion` → primera asignación → `asignado`. Una nueva clasificación puede cambiar la prioridad, y una reasignación conserva cada responsable en `asignaciones_ticket` con actor, fecha y motivo obligatorio. No se implementan aún gravedad técnica, SLA, atención ni resolución: D-07 debe definir su semántica. Gravedad y prioridad no se confunden.

**Permisos provisionales:** Administrador consulta y gestiona globalmente; Supervisor consulta procesos con asignación explícita y clasifica/asigna solo si además supervisa el área; Operador registra en procesos activos asignados y consulta únicamente tickets propios o asignados con acceso vigente al proceso; Auditor consulta procesos asignados sin escribir. El responsable asignable en M7.1 es un Operador activo del área y proceso, con asignación explícita vigente. Las rutas, consultas, formularios y acciones aplican la misma matriz en servidor. Su ratificación institucional sigue pendiente en D-02/D-07.
Un proceso desactivado conserva sus tickets para consulta, pero no admite nuevas clasificaciones ni asignaciones hasta reactivarse.

`token_envio` único evita duplicados del formulario. Las decisiones usan transacción, bloqueo de la fila de ticket, `version` enviada por el formulario y actualización condicional; una versión obsoleta exige recargar. El índice `(ticket_id, numero)` conserva el orden del historial de asignaciones. La auditoría registra actor, fecha, entidad, IDs, tipo, prioridad, estado y responsable; no copia título, descripción ni motivo de reasignación. La migración `2027_02_01_000001_crear_tickets_m71.php` es aditiva y se niega a revertir si hay tickets o asignaciones.

**M7.2–M7.4:** M7.2 incorpora adjuntos privados, notas y atención, según la sección 22. M7.3 incorpora derivación explícita de fallas a correctivos, según la sección 23. M7.4 incorpora resolución, verificación, cierre, reapertura mínima y el control real de incidencias (sección 24). La derivación a proyectos queda pendiente. Registrar tickets no demuestra por sí solo que no haya incidencias pendientes y nunca habilita el cierre definitivo: M10 sigue pendiente.

## 22. M7.2 — Atención y seguimiento de tickets

M7.2 amplía la misma ficha de M7.1 y cumple la parte de actuaciones, notas y adjuntos privados de RF-059. La única transición nueva es `asignado → en_atencion`, iniciada por el Operador responsable activo, asignado al proceso y área vigentes. No se puede iniciar sin clasificación, prioridad y asignación de M7.1. La transición valida `version`, bloquea el ticket y crea un seguimiento de tipo `estado` con actor y fecha del servidor. Un reenvío o versión obsoleta no genera una segunda transición. No se agregan estados de resolución, cierre ni reapertura.

Las actuaciones (`actuacion`, `comentario`) las registra únicamente el Operador responsable mientras el ticket está en atención. El Supervisor del área y proceso, o el Administrador con permiso expreso `tickets.supervisar`, registran `observacion`; no se atribuyen actuaciones técnicas. El solicitante solo consulta, salvo que también sea el responsable vigente. El Auditor solo lee. Proceso inactivo, cuenta desactivada o asignación revocada bloquean nuevas escrituras; el historial sigue visible según M7.1. Reasignar un ticket en atención lo devuelve a `asignado` y deja transición histórica; el nuevo responsable debe iniciar su propia atención.

`seguimientos_ticket` conserva ticket, actor, tipo, nota, estado anterior/nuevo cuando aplica y fecha; `token_envio` único evita duplicar formularios. Los registros no se editan ni eliminan mediante modelos o rutas. `evidencias_ticket` asocia como máximo un archivo privado a cada seguimiento, con ticket, actor, fecha, ruta generada, nombre seguro, MIME y tamaño. Una clave foránea compuesta impide relacionarlo con un seguimiento de otro ticket. La migración `2027_02_10_000001_crear_seguimientos_ticket_m72.php` es aditiva y se niega a revertir con datos.

Se reutilizan el disco `privado` y los límites de `Evidencia` (JPG, PNG o PDF hasta 10 MB); tipo real y extensión se validan. El archivo se escribe con UUID, fuera de la ruta pública, y se elimina si falla la transacción. La descarga exige `TicketPolicy::view`, verifica ticket y seguimiento en la consulta y responde con `nosniff` y `private, no-store`. La bitácora general guarda solo actor, evento e IDs; la nota permanece únicamente en el seguimiento autorizado. La ficha presenta reporte original, clasificación, asignaciones y línea de tiempo cronológica.

D-07/D-10 quedan pendientes para reglas institucionales de comentarios del solicitante, plazos, tipos adicionales de adjuntos, retención y resolución. M7.3 incorpora derivación a correctivos y M7.4, resolución y verificación (sección 24). M7.2 no habilita el cierre de M5.

## 23. M7.3 — Derivación de ticket de falla a correctivo

Una falla clasificada, con prioridad y Operador asignado activo en el área y proceso, puede generar **una sola** orden correctiva. La derivación es una acción expresa del Supervisor que gestiona el proceso, o del Administrador si conserva los permisos de `TicketPolicy::derivarCorrectivo` y `OperacionPolicy::create`; consultar el ticket no basta. El servidor revalida proceso activo, subárea, activo y acceso vigente del ejecutor. Las solicitudes no derivan: requieren reclasificación autorizada. Un ticket ya vinculado conserva su tipo `falla`; cambios posteriores de prioridad no reescriben la orden.

Se reutiliza `RegistrarMantenimientoCorrectivo`, que crea la operación central M5 en `borrador`, su actividad inicial y `ordenes_correctivas`. El origen es `ticket`; `ticket_id` identifica el expediente y la fecha y descripción de la falla proceden del reporte original. `reportado_por_id` conserva al solicitante original; el actor de derivación queda en el seguimiento y auditoría. El Supervisor de la orden y las fechas previstas se eligen al derivar; el ejecutor es el responsable vigente del ticket. La orden no recibe aprobación, ejecución ni recepción automáticas. El ticket tampoco se resuelve por derivarla.

La migración `2027_02_20_000001_vincular_correctivos_con_tickets_m73.php` añade clave foránea y unicidad a la columna opcional existente `ordenes_correctivas.ticket_id`. Los reportes manuales siguen con valor nulo. La acción bloquea la fila, exige la versión presentada, avanza la versión de forma condicional y realiza todos los cambios en una transacción. El índice único decide ante dos derivaciones concurrentes: el reenvío recupera la misma orden y no duplica el seguimiento. Los conflictos de bloqueo dan un error controlado. La reversión se niega si existen vínculos; SQLite solo reconstruye la tabla si está vacía, porque no admite retirar la clave foránea por nombre.

El seguimiento inmutable de tipo `derivacion` muestra actor, fecha y código de orden en la línea de tiempo. La auditoría general conserva solo identificadores, sin copiar el reporte completo. El ticket muestra la orden y su estado; el enlace depende de `OperacionPolicy::view`. La orden muestra el código y tipo del ticket; su enlace depende de `TicketPolicy::view`. Las actuaciones M7.2 permanecen intactas. Una reasignación posterior del ticket no altera retroactivamente el ejecutor de la orden.

**Pendientes:** D-07 debe ratificar quién deriva, si se admitirán otras derivaciones y el tratamiento de nuevas fallas después de crear una orden. M8 definirá la relación con proyectos. M7.4 (sección 24) verifica recepción técnica, resolución y cierre del ticket e integra `ControlIncidenciasOrden`; el cierre definitivo M5 sigue bloqueado por M10. Percona 8.4 requiere validación de concurrencia y migración en un entorno aislado antes de aplicarlas a datos existentes.

## 24. M7.4 — Resolución, verificación y cierre de incidencias (pendiente de validación)

M7.4 completa el ciclo del ticket y sustituye `IncidenciasNoDisponibles` por un control real (`IncidenciasDeOrden`) en `ControlIncidenciasOrden`. Reutiliza la ficha del ticket, `seguimientos_ticket`, `evidencias_ticket`, la bitácora general, la recepción técnica M5.4 y el modelo de aprobadores designados de M5.3. No crea otra entidad de recepción, autorización ni seguimiento, ni genera órdenes o autorizaciones automáticas.

- **Estados y transiciones.** Se añaden `pendiente_verificacion` («Pendiente de verificación») y `cerrado` («Resuelto y cerrado»); los estados de M7.1–M7.3 conservan su significado. El ciclo queda así:
  1. `pendiente_clasificacion` → `pendiente_asignacion` → `asignado` → `en_atencion` (M7.1–M7.2).
  2. `en_atencion` → `pendiente_verificacion` (propuesta de resolución).
  3. Desde `pendiente_verificacion`, la verificación decide: **conforme** → `cerrado`, o **devuelta** → `en_atencion`.
  4. `cerrado` → `en_atencion` solo mediante la reapertura mínima.
  No se salta de registrado o asignado a cerrado, y ninguna ruta cambia el estado directamente. Cada transición bloquea la fila del ticket, exige la `version` del formulario, actualiza de forma condicional, registra un seguimiento inmutable (tipos `resolucion`, `verificacion`, `reapertura`) con actor, fecha del servidor y estados, y deja un evento de auditoría. Con el ticket en verificación o cerrado no se clasifica, reasigna, comenta ni adjunta.
- **Propuesta de resolución (`ProponerResolucionTicket`, `resoluciones_ticket`).**
  - Solo el Operador responsable activo, con acceso vigente al proceso y el ticket en atención.
  - Registra la solución aplicada (10–5000 caracteres), el resultado (5–2000), observaciones opcionales, el número correlativo por ticket, el autor y la fecha del servidor.
  - Puede citar evidencias ya registradas en el mismo ticket (`evidencias_resolucion_ticket`). La clave compuesta `(evidencia, ticket)` impide citar archivos de otro ticket aunque se manipule el ID, y los archivos siguen siendo privados y con descarga autorizada.
  - `token_envio` único evita duplicados. La propuesta es inmutable y no equivale a una verificación.
- **Verificación independiente (`DecidirVerificacionTicket`, `verificaciones_ticket`).**
  - **Quién verifica (regla provisional):** un Supervisor activo, aprobador designado y vigente del área del proceso (el mismo modelo de M5.3), que supervise esa área y tenga acceso explícito al proceso (`TicketPolicy::verificarResolucion`). No basta con ser Supervisor. El Administrador y el Auditor no verifican, de modo que el rol no permite eludir la separación de funciones.
  - **Quién no puede verificar, aunque sea aprobador (`VigenciaResolucionTicket::impedimentoVerificacion`, la misma regla para la acción y la ficha):**
    - quien propuso la resolución o es responsable del ticket;
    - el supervisor de la orden correctiva vinculada o quien sea responsable de alguna de sus actividades;
    - quien ejecutó, registró o corrigió la intervención técnica.
  - **Decisiones:** conforme o devuelta; la devolución exige motivo (5–2000 caracteres) y devuelve el ticket a atención.
  - **Inmutabilidad:** una sola decisión por propuesta (UNIQUE y clave compuesta hacia la propuesta del mismo ticket), sin edición ni borrado. Un reenvío idéntico es idempotente; otra decisión sobre una propuesta ya decidida se rechaza. Cada nueva propuesta exige una nueva verificación.
  - **Concurrencia:** se bloquean el ticket, la propuesta y la orden vinculada. Un bloqueo de SQLite se informa como conflicto controlado.
- **Tickets con orden correctiva (M7.3).**
  - Se comprueba la integridad del vínculo: origen `ticket`, `ticket_id` recíproco y el mismo proceso, subárea y activo que el ticket. Si no se cumple, el resultado es *no verificable*.
  - La conformidad del ticket exige que la última recepción técnica de la orden sea conforme y vigente: la orden en revisión y la huella del trabajo sin cambios desde la decisión. Una orden finalizada conserva esa recepción si su huella no cambió, para que el cierre de la orden no invalide el ticket.
  - **No** se exige la orden finalizada, porque sería una dependencia circular con su propio cierre.
  - Una orden cancelada, una recepción devuelta o pendiente, o una recepción que perdió vigencia impiden la conformidad. La devolución del ticket no depende de la orden.
  - La verificación conforme guarda la recepción verificada y su huella (`recepcion_orden_id`, `huella_recepcion`).
- **Cierre.** Solo una verificación conforme válida cierra el ticket y fija `cerrado_at`. Quedan conservados la resolución verificada, el responsable de ejecución, el verificador, las fechas de propuesta, verificación y cierre, y todo el historial. Nada se borra. Se registran los eventos `ticket.resolucion_propuesta`, `.verificacion_devuelta`, `.verificacion_conforme`, `.cerrado` y `.reabierto`, solo con identificadores: la solución, el resultado y los motivos permanecen en la ficha autorizada.
- **Pérdida de vigencia y reapertura mínima (política provisional).**
  - `VigenciaResolucionTicket::cierreVigente` recalcula en cada consulta si el cierre sigue siendo válido:
    - el ticket está cerrado, su última propuesta tiene una verificación conforme íntegra y de una persona distinta del autor;
    - la recepción de la orden sigue conforme y vigente;
    - esa recepción es la misma (id y huella) que se verificó.
  - Si el cierre deja de ser válido, la ficha lo advierte y el control M7 de la orden queda bloqueado o no verificable. El estado del ticket no cambia por sí solo, para conservar el cierre histórico.
  - El verificador autorizado puede reabrir con motivo obligatorio **solo** si la verificación perdió vigencia. La reapertura anula `cerrado_at` y devuelve el ticket a atención; la verificación anterior se conserva y se exige una nueva propuesta y verificación.
- **Control de incidencias de M5 (`IncidenciasDeOrden`).** El alcance es la única relación explícita modelada entre tickets y órdenes, `ordenes_correctivas.ticket_id` (M7.3). No se bloquean órdenes por tickets ajenos del mismo proceso. Cada resultado se presenta con el prefijo «Incidencias (M7)»:

  | Resultado | Cuándo |
  |---|---|
  | **Cumplido** | El ticket vinculado está cerrado con verificación vigente, o la orden es un correctivo manual sin ticket: la consulta completa de la relación no devuelve incidencias vinculadas. |
  | **Bloqueado** («Pendiente» en el modelo) | El ticket vinculado está sin resolver, devuelto o en verificación; o su cierre perdió vigencia (recepción cambiada, devuelta u orden cancelada). |
  | **No verificable** | Orden general o preventiva sin relación de tickets modelada (no se presume que no tenga incidencias); vínculo incoherente (origen, ticket inexistente o recíproco roto); cambio de alcance; verificación no íntegra; esquema ausente o fallo de consulta. |

  La comprobación ocurre en el servidor, en `RequisitosOrden::cierreTecnico`, y la lista de requisitos de la orden muestra Cumplido, Bloqueado o No verificable con su motivo.
- **M10 sigue bloqueando.** `VerificarCierreOperacion` exige ahora también el requisito financiero, y la interfaz de la orden lo incluye entre los bloqueos de «Finalizar operación». Antes, M7 «no verificable» bastaba para bloquear; con M7 cumplido, `FinanzasNoDisponibles` (sin cambios, «no verificable») mantiene bloqueada la finalización definitiva. La prueba del punto de integración de M5.4 se actualizó en consecuencia: finaliza solo si M7 y M10 se acreditan.
- **Indicadores RF-061 (`IndicadoresTicket`).** Se calculan solo con marcas reales, en minutos desde el registro, sin SLA, metas ni plazos:
  - tiempo hasta la primera atención (primer paso de `asignado` a `en_atencion`);
  - tiempo hasta la resolución verificada (la propuesta que obtuvo la conformidad vigente);
  - tiempo hasta el cierre verificado (`cerrado_at`).

  Además se muestran la primera propuesta, el número de devoluciones y el de reaperturas, y la ficha distingue tickets abiertos de cerrados. Las devoluciones prolongan el tiempo de resolución. Una reapertura anula el cierre, que se mide hasta el nuevo cierre. El tablero gerencial queda para M11.
- **Migración `2027_03_01_000001_resoluciones_verificaciones_ticket_m74.php`:** aditiva. Añade `tickets.cerrado_at`, `resoluciones_ticket`, `evidencias_resolucion_ticket`, `verificaciones_ticket` y un índice único `(id, ticket_id)` en `evidencias_ticket` para la clave compuesta. Claves foráneas sin cascada; `down()` se niega si hay propuestas o decisiones.
- **Decisiones institucionales pendientes (D-07):**
  - si deben verificar aprobadores designados o un rol de verificación distinto, y si el solicitante debe confirmar;
  - si la conformidad de un ticket sin orden exige evidencia mínima;
  - política definitiva de reapertura (plazo, quién la pide, si un ticket cerrado y vigente puede reabrirse por reincidencia);
  - relación de tickets con órdenes generales, preventivas y proyectos (M8), que hoy queda como no verificable;
  - SLA y metas de tiempos.
  Percona 8.4 requiere validar la concurrencia y la migración en un entorno aislado.

## 25. M8.1 — Registro de proyectos, alcance y modalidades de ejecución (pendiente de validación)

Alcance de M8.1: RF-062, RF-063, UX-36 y UX-37. RF-064 y RF-065 se implementan en M8.2; RF-066–RF-071 quedan para fases siguientes. No hay entregables, gastos, pagos ni avance financiero.

- **Modelo.** `proyectos` es una ficha especializada sobre **una** orden central de M5 (`operacion_id` NOT NULL, UNIQUE, FK `restrictOnDelete`): una orden no puede tener dos proyectos y no se puede borrar una orden con proyecto.
  - En la orden viven proceso, subárea, activo, área (la del proceso), supervisor a cargo, prioridad, nombre, objetivo, período y estado operativo; no se duplican.
  - En el proyecto viven solo los datos que M5 no representa: `alcance`, `modalidad`, `coordinador_id` opcional, autor, `version`, `token_envio` y el código público `PRY-AAAA-NNNNN`, derivado del identificador (único e inmutable; el modelo rechaza cambiar código, orden o autor y borrar proyectos).
  - `versiones_proyecto` guarda instantáneas inmutables: la versión 1 al registrar y N+1 por cada edición efectiva, con nombre, objetivo, alcance, modalidad, coordinador, período, motivo y autor. Permiten comparar la versión anterior y la nueva.
- **Fechas previstas.** Son el período de la orden central. M5 exige período a toda orden, por lo que en M8.1 son obligatorias (decisión provisional; ver pendientes).
- **Modalidades** (`ModalidadProyecto`), declaración inicial que no acredita ejecutores:

  | Modalidad | Significado | Preparación para ejecutar (`ControlPreparacionProyecto`) |
  |---|---|---|
  | Interna | Trabajo previsto para personal institucional. | Desde M8.3: hitos con entregables internos, cada uno con ejecutor institucional válido (asignación o responsable de la actividad M5 vinculada). Ver §27. |
  | Externa | Uno o varios proveedores o contratistas. | Contratos (M8.2): evaluación documental real. Ejecutores externos (M8.3): entregables externos asignados a proveedores con contrato acreditado. Ver §27. |
  | Mixta | Personal institucional y ejecutores externos. | Ambos grupos de requisitos; elegir «Mixta» no acredita ninguno. |

  `CambiarEstadoOperacion` consulta el contrato al pasar de *planificada* a *en ejecución*, después de la autorización técnica de M5: una orden de proyecto externo o mixto no inicia mientras M8.2/M8.3 no registren su implementación. La ficha muestra cada requisito con su estado real.
- **Alta (`CrearProyecto`).** Una sola transacción, idempotente por `token_envio` (`RegistrarEnvioUnico`):
  1. autoriza `create` (proyectos.gestionar y poder crear órdenes);
  2. valida el proceso (activo, asignado y con área);
  3. crea la orden en borrador con `CrearOperacion` (`ResolverContextoOperacion` revalida proceso, subárea y activo con filas bloqueadas);
  4. comprueba que la orden es nueva, está en borrador y no tiene correctivo, ocurrencia ni proyecto;
  5. valida el coordinador sobre su fila bloqueada;
  6. crea la ficha, el código y la versión 1, y audita `proyecto.creado` (la orden se audita como `operacion.creada`).

  No planifica, no solicita ni concede autorizaciones y no inicia la ejecución. Cualquier fallo revierte la orden y la ficha.
  - Un reenvío devuelve el proyecto existente.
  - Un token de otra cuenta se rechaza sin revelar nada.
  - Ante dos envíos concurrentes, los índices únicos (`token_envio` en ambas tablas y `operacion_id`) hacen fallar el segundo.
- **Coordinador interno (`ValidarCoordinadorProyecto`).** Cuenta activa, Supervisor u Operador, con asignación vigente al proceso y del área de la orden (Supervisor: área a su cargo; Operador: su área). Coordinar concede solo la consulta del proyecto. Se revalida en cada edición efectiva contra el contexto final de la orden: una cuenta desactivada, sin asignación vigente o de otra área hace fallar toda la edición (sin cambios parciales, versión ni auditoría) y no se sustituye automáticamente.
- **Edición (`ActualizarProyecto`).** Solo con la orden en borrador. Bloquea operación → proyecto en ese orden (el mismo de `CambiarEstadoOperacion`) y reautoriza sobre las filas bloqueadas.
  - Exige la `version` vigente: un formulario obsoleto se rechaza sin sobrescribir.
  - Nombre, objetivo y período se actualizan con `ActualizarOperacion` (reglas y auditoría de M5); alcance, modalidad y coordinador, en la ficha.
  - Cambiar el alcance o la modalidad exige motivo. Sin cambios no se crea versión.
  - Proceso, subárea, activo, supervisor, prioridad y estado se rechazan (`prohibited`): se gestionan en la orden.
  - Con la orden planificada o posterior, el proyecto no se edita (403), ni siquiera por el Administrador: no hay cambios silenciosos de alcance y el flujo de reautorización queda pendiente.
- **Protección de la orden central frente a M5 (regla única en `ActualizarOperacion`).** `ActualizarOperacion` es la única acción que escribe nombre, objetivo, área, contexto y fechas de una orden; las demás solo cambian estado o código. En una orden con proyecto, los campos de `ActualizarOperacion::CAMPOS_PROYECTO` (`nombre`, `objetivo`, `area_id`, `proceso_id`, `subarea_id`, `activo_id`, `fecha_inicio`, `fecha_limite`) solo cambian por `ejecutarDesdeProyecto`.
  - Esa entrada solo la usa `ActualizarProyecto`. Exige que la orden sea la del proyecto y esté en borrador, con las filas ya bloqueadas, la versión validada y la versión N+1 publicada en la misma transacción.
  - El formulario genérico rechaza en el servidor cualquier cambio de esos campos, en cualquier estado y para cualquier rol, Administrador incluido. Enviar el mismo valor no cuenta como cambio.
  - En borrador, el mensaje remite a la edición del proyecto. Desde la planificación, explica que el cambio requiere un flujo de reautorización aún no disponible; esto incluye la reprogramación de fechas de la orden central (D-06).
  - Un envío que mezcla cambios permitidos y protegidos se rechaza entero.
  - Siguen disponibles en M5 la descripción, el supervisor (con las reglas de M5) y la prioridad, además del ciclo de estados, las autorizaciones y la recepción.
  - En la interfaz, el formulario de órdenes muestra esos campos de solo lectura, sin selector de área ni contexto, con un aviso y un enlace a la edición del proyecto. La interfaz es solo una ayuda; la regla se aplica en el servidor.
  - Las órdenes generales, preventivas y correctivas no cambian.
- **Contexto fijo.** El proceso, la subárea y el activo de un proyecto quedan fijos desde su registro (decisión provisional D-06): ni el formulario del proyecto (`prohibited`) ni el de órdenes los cambian. Por eso el coordinador no puede quedar incompatible por un cambio de contexto; si en el futuro se admite, `ActualizarProyecto` deberá revalidar contexto y coordinador sobre el resultado final.
- **Permisos** (`proyectos.consultar`, `proyectos.gestionar`; matriz provisional hasta su ratificación institucional):

  | Rol | Consulta | Registra / edita |
  |---|---|---|
  | Administrador | Todos | Sí; no aprueba nada por serlo (las autorizaciones son de M5). |
  | Supervisor | Orden de un área a su cargo, que supervisa o proyecto que coordina, con asignación vigente al proceso | En procesos asignados de sus áreas a cargo |
  | Operador | Solo los que coordina, con asignación vigente al proceso | No |
  | Auditor | Todos, con historial *(C-02: provisional del código; contradice D-02, alcance acordado por procesos asignados)* | No |

  `ProyectoPolicy` y `Proyecto::scopeVisiblePara` usan el mismo criterio en rutas, acciones, listados y vistas. Ver la orden no da acceso al proyecto, ni a la inversa: la ficha del proyecto enlaza la orden solo con `view` sobre la orden, y la de la orden enlaza el proyecto solo con `view` sobre el proyecto. El historial de versiones lo ven el Auditor y quienes gestionan.
- **Pantallas.**
  - Bandeja (`/proyectos`): filtros por proceso, modalidad, estado y texto (lista cerrada), paginación de 15, estado real de la orden y sin cifras de avance.
  - Alta: proceso, subárea y activo dinámicos; coordinadores aptos por proceso; mensajes en español.
  - Ficha: datos generales, orden central, preparación de la modalidad, contratos accesibles, historial de versiones y secciones futuras marcadas «Pendiente» (hitos, ejecutores, conformidad, garantías y seguimiento financiero), sin datos ficticios.
  - Edición: formulario aparte.
  - La ficha de la orden muestra «Orden central del proyecto …».
- **Despacho.** «Crear proyecto» deja de ser una acción futura. Se ofrece con `create` sobre `Proyecto` y precarga proceso, subárea y activo desde la sesión revalidada (`ContextoDespacho::resolver`); la URL no lleva IDs y el servidor vuelve a validarlo todo al guardar.
- **Controles M7/M10.** Una orden de proyecto no tiene relación de tickets modelada: `IncidenciasDeOrden` la deja no verificable con el detalle «Orden central del proyecto …: todavía no existe una relación verificable entre proyectos y tickets (se implementará en M8.5). No se presume que el proyecto carezca de incidencias.» `FinanzasNoDisponibles` no cambia y el cierre definitivo de M5 sigue bloqueado.
- **Puntos de integración.**
  - M8.2: proveedores, contratos y vigencias evalúan el requisito contractual de `ControlPreparacionProyecto`; M8.3 permanece no verificable.
  - M8.3: hitos, entregables, cronograma y asignaciones internas/externas sustituyen la comprobación de personal institucional por la distribución por hito.
  - M8.4: recepción, conformidad, devoluciones y garantías.
  - M8.5: relación con tickets (y su control de incidencias), seguimiento consolidado, avance físico y referencias a datos financieros reales de M10.
- **Migración `2027_04_01_000001_crear_proyectos_m81.php`:** aditiva y compatible con SQLite y MySQL/Percona. Crea `proyectos` y `versiones_proyecto` con FK sin cascada e índices únicos; `down()` se niega si existen proyectos o versiones.
- **Decisiones institucionales pendientes (D-06):**
  - ratificar la matriz de permisos y si el Operador coordinador debe ver la orden;
  - si las fechas previstas del proyecto pueden diferir del período de la orden o quedar sin definir;
  - si un proyecto puede tener varias órdenes (hoy 1:1);
  - si el contexto (proceso, subárea, activo) podrá cambiarse después del registro y si la orden central podrá reprogramarse tras planificar (hoy bloqueado hasta definir la reautorización);
  - el flujo de reautorización para cambios de alcance posteriores a la planificación;
  - si la modalidad interna exige más que responsables en M5.

  Percona 8.4 requiere validar concurrencia y migración en un entorno aislado.

## 26. M8.2 — proveedores y contratos (RF-064/RF-065)

- `proveedores` guarda empresas reales, código `PRV-NNNNNN`, razón social normalizada de coincidencia exacta, identificador registral opcional y contacto comercial. La clave normalizada evita duplicados exactos sin fusionar nombres parecidos. Se desactiva sin borrar contratos. `versiones_proveedor` conserva cada alta, modificación y desactivación.
- `contratos` pertenece a un `proyecto` externo o mixto y no crea otra orden M5. Código `CTR-NNNNNN`, referencia única por proyecto, objeto, alcance, valor decimal y moneda ISO, fechas y estado administrativo. `contrato_partes` relaciona uno o varios proveedores; la parte institucional está implícita en el proyecto. No se inventan personas externas ni cuentas. `versiones_contrato` conserva cambios y motivos. El valor contractual no crea presupuesto, obligación, gasto o pago M10.
- Estados: `borrador → formalizado → terminado/cancelado`. La formalización se registra expresamente con fecha, motivo y documento de tipo contrato de la versión vigente; comprueba proveedores activos y vencimiento. Es **registro documental administrativo**, no aprobación jurídica o financiera. La vigencia visible se calcula a partir de fechas reales y distingue “por iniciar”, “vigente” y “vencido” del estado formalizado. Editar un formalizado crea nueva versión en borrador; exige nuevo documento y nueva formalización. Las versiones y documentos anteriores permanecen.
- `documentos_contrato` referencia contrato y versión, conserva tipo, autor, fecha, nombre original y ruta aleatoria en el disco `privado`. PDF, JPG y PNG hasta 10 MB. La descarga exige `ContratoPolicy::descargar`; no hay URL pública. Una escritura de base fallida retira el archivo nuevo. El documento histórico no se sobrescribe ni se elimina desde la aplicación.
- `PreparacionModalidadProyecto` declara el requisito contractual **cumplido** solo si encuentra contrato formalizado, documentado, actualmente vigente y con partes activas. En otros casos queda **pendiente**. Desde M8.3 el requisito `ejecutores_externos` se evalúa con asignaciones reales (§27); un contrato sin trabajo asignado sigue sin acreditar ejecutores ni iniciar la ejecución. Las autorizaciones M5, el control M7 y el bloqueo financiero M10 no cambian.
- Permisos provisionales: Administrador crea y edita proveedores; Supervisor y Auditor consultan el catálogo, Operador no accede. Administrador y Supervisor registran/editan contratos únicamente si `ProyectoPolicy::update` autoriza el proyecto en borrador; Auditor consulta contratos y documentos de proyectos accesibles; Operador no tiene acceso contractual por defecto. Ningún rol aprueba jurídicamente o financieramente por su nombre. Formularios, acciones, listados y descarga revalidan alcance y cuenta activa.
- La migración `2027_04_10_000001_crear_proveedores_contratos_m82.php` solo añade tablas con FK restrictivas, unicidad de códigos, referencias, versiones y tokens de envío. `down()` se niega cuando haya datos históricos. SQLite aislado valida estructura; queda pendiente verificar contención real y bloqueo concurrente en Percona 8.4.
- D-06 pendiente: autoridad institucional de formalización y homologación, documentación mínima por tipo de contrato, reglas para proyectos internos con contratación excepcional, múltiples contratos obligatorios, monedas admitidas, aprobaciones económicas, plazos de alerta, manejo de modificaciones tras planificación y relación con ejecutores M8.3, garantías M8.4 y obligaciones M10. Hasta ratificación, la formalización es un registro documental y los permisos descritos son provisionales.

## 27. M8.3 — Hitos, entregables y asignación de ejecutores (RF-066/RF-067, UX-38/UX-41; pendiente de validación)

- **Modelo.** Migración aditiva `2027_04_20_000001_crear_cronograma_proyectos_m83.php`.
  - `hitos_proyecto`: proyecto, secuencia y código permanentes (`H01`), nombre, descripción, resultado esperado, fechas previstas, orden de presentación, estado de planificación (`planificado`/`retirado`), versión, autor y fechas del servidor.
  - `entregables_proyecto`: hito y proyecto (FK compuesta `(hito_id, proyecto_id)` → `hitos_proyecto(id, proyecto_id)`), código `H01-E01`, nombre, resultado verificable, criterio de aceptación, fecha comprometida, parte que lo ejecuta (`tipo_ejecucion`: interna/externa), actividad M5 vinculada opcional, estado y versión.
  - `asignaciones_ejecutor`: entregable y proyecto (FK compuesta), tipo, usuario **o** proveedor con contrato, responsabilidad concreta, fechas de participación opcionales, actor, retiro con motivo, actor y fecha. FK compuestas `(contrato_id, proyecto_id)` → `contratos(id, proyecto_id)` (índice único nuevo, sin alterar M8.2) y `(contrato_id, proveedor_id)` → `contrato_partes`: un contrato ajeno o un proveedor que no es parte se rechazan también en base. La base impide mezclar usuario y proveedor o dejar vacío el ejecutor exigido (interna = solo usuario; externa = proveedor y contrato sin usuario): en MySQL/Percona con el CHECK `asignaciones_ejecutor_tipo_check`; en SQLite, que no admite `ALTER TABLE … ADD CONSTRAINT` y para el que el Blueprint de Laravel 12 no genera CHECK, con disparadores `BEFORE INSERT/UPDATE` equivalentes (`RAISE(ABORT)`). Las pruebas lo verifican en SQLite con SQL directo; la rama MySQL/Percona queda pendiente del entorno aislado. El modelo y `GestionAsignaciones` repiten la regla.
  - `historial_cronograma_proyecto`: instantánea inmutable de cada alta, edición o retiro (`unique(entidad, entidad_id, version)`).
  - `nombre_vigente` y `clave_activa` son únicas y se anulan al retirar: impiden hitos, entregables o asignaciones duplicados sin borrar historia. `down()` se niega si hay datos.
- **Reglas.**
  - El hito queda dentro del período de la orden central; la fecha comprometida del entregable, dentro de su hito; la participación de una asignación, dentro del hito (si no se indica, va del inicio del hito a la fecha comprometida).
  - Tipos de entregable por modalidad (provisional D-06): interna → solo interno; externa → solo externo; mixta → ambos. No se exige que cada hito tenga las dos partes.
  - El entregable no es una actividad. La actividad M5 vinculada es opcional, de la misma orden, no cancelada y no vinculada a otro entregable vigente; no se crean actividades automáticamente ni se duplican costos.
  - Un vencimiento no completa un hito. M8.3 no tiene estados de conformidad: presentación, verificación, aceptación, rechazo y devolución son de M8.4.
  - Retirar exige motivo y no deja dependientes colgando: hitos con entregables vigentes o entregables con asignaciones activas no se retiran.
  - `ActualizarProyecto` rechaza un período que deje hitos fuera y un cambio de modalidad incompatible con entregables vigentes.
- **Asignaciones.**
  - Interna: misma regla que el coordinador (`ValidarCoordinadorProyecto::apto`): cuenta activa, Supervisor u Operador, asignación vigente al proceso y área de la orden.
  - Externa: proveedor activo, parte del contrato, contrato del mismo proyecto no terminado ni cancelado (en borrador se admite para planificar antes de la firma) cuya vigencia registrada cubre la participación. Se asigna la empresa del contrato; no se inventan personas externas.
  - El tipo debe coincidir con el del entregable. Las filas no se editan: se retiran y se registra otra.
- **Preparación (`PreparacionModalidadProyecto`)**, en tres grupos, siempre con el estado actual:

  | Clave | Grupo | Cumplido cuando… |
  |---|---|---|
  | `cronograma` | Operativa | Hay hitos vigentes y cada uno tiene entregables vigentes. |
  | `personal_interno` (interna/mixta) | Ejecutores | Cada entregable interno tiene una asignación interna activa o una actividad M5 vinculada cuyo responsable conserva alcance. |
  | `contratos` (externa/mixta) | Contractual | Todo contrato usado por asignaciones activas está acreditado (formalizado, documentado, vigente hoy, partes activas); sin asignaciones, basta uno (regla M8.2). |
  | `ejecutores_externos` (externa/mixta) | Ejecutores | Cada entregable externo tiene un proveedor activo, parte de un contrato acreditado del proyecto cuya vigencia cubre la participación. |

  - Estados: *Cumplido*; *Bloqueado* (se almacena como `EstadoRequisito::Pendiente`: obligación concreta sin satisfacer o relación inválida); *No verificable* (faltan datos: no hay hitos, o no hay entregables de esa parte). Una colección vacía nunca cuenta como cumplida. Un contrato sin trabajo asignado no acredita ejecutores.
  - Una pérdida posterior de vigencia, de actividad del proveedor o de alcance del usuario afecta la preparación actual sin borrar la asignación.
  - Cumplir todo solo retira el bloqueo de M8: `CambiarEstadoOperacion` sigue exigiendo la autorización técnica y demás requisitos de M5. El control de incidencias M7 y el bloqueo financiero M10 no cambian.
- **Permisos.** `ProyectoPolicy::planificar` = `update`: orden central en borrador y gestión del proyecto (Administrador; Supervisor de sus áreas con proceso asignado). Después de planificar nadie cambia hitos, entregables ni responsables, Administrador incluido; no se inventa reautorización. Operador: consulta los proyectos que coordina o en los que tiene una asignación interna activa (también Supervisor, con proceso al alcance), sin planificar. Auditor: consulta e historial. Ver un proyecto no da acceso a contratos ni a sus documentos privados (`contratos.consultar` sigue siendo necesario).
- **Concurrencia e idempotencia.** Bloqueo operación → proyecto → hito/entregable/asignación; reautorización sobre filas bloqueadas; altas con `token_envio` (`RegistrarEnvioUnico`; un token de otro proyecto o entregable se rechaza); ediciones con versión (formularios obsoletos se rechazan); secuencias con `max + 1` bajo el bloqueo del proyecto y unicidad en base. Rutas anidadas con `scopeBindings`: un ID ajeno da 404. `can:planificar` se evalúa antes de validar.
- **Auditoría.** Entidades `hito`, `entregable` y `asignacion_ejecutor`: nombres de campos e IDs, sin textos libres, responsabilidades ni motivos.
- **Interfaz.** La ficha del proyecto sustituye las secciones pendientes de hitos y ejecutores por el cronograma real (hitos ordenados, fechas, entregables, responsables internos y externos, validez del ejecutor y alertas de planificación incompleta) y agrupa la preparación en operativa, contractual y de ejecutores. Ficha del hito con entregables, criterios, ejecutores activos y retirados, formularios dependientes del tipo y del proyecto, retiro con motivo e historial. Sin porcentajes ni cifras financieras.
- **Pendiente de ratificación (D-06).** Tipos admitidos por modalidad; admitir contratos en borrador al planificar; exigir participación con fechas explícitas; si un Operador asignado debe ver todo el proyecto o solo su trabajo; reautorización del cronograma tras planificar; personas externas individuales cuando el contrato lo prevea. Dependencias: M8.4 (presentación, verificación independiente, aceptación, rechazo, devoluciones, evidencias privadas y garantías), M8.5 (seguimiento consolidado, avance físico y tickets) y M10 (aportaciones, gastos y pagos; las asignaciones no crean costos). Percona 8.4: validar el CHECK, las FK compuestas y la contención real en un entorno aislado.

## 28. M8.4 — Recepción de entregables y garantías (RF-069/RF-070; pendiente de validación)

- **Estados.** `EstadoRecepcionEntregable` (pendiente, presentado, devuelto, conforme) se deriva de la última presentación y su decisión; el estado de planificación M8.3 no cambia. Una conformidad emitida sobre otra versión del entregable o con otra huella del criterio de aceptación cuenta como pendiente.
- **Presentaciones.** `presentaciones_entregable`: número por entregable, versión, `criterio_hash`, tipo, ejecutor interno o asignación, proveedor, contrato y versión contractual externos, `personal_declarado`, resultado, observaciones, instantánea `condiciones` y registrador. `evidencias_entregable`: archivos privados (`ArchivosPrivados`: MIME real JPG, PNG o PDF, 10 MB, nombre UUID con la extensión deducida del MIME). `PresentarEntregable` guarda los archivos antes de la transacción y los elimina si falla; bloquea orden, proyecto y entregable, reautoriza, comprueba versión, autorización técnica vigente y estado, y es idempotente por `token_envio` con nueva comprobación de permisos.
- **Verificación.** `DecidirPresentacion` bloquea las mismas filas y la presentación; exige orden en ejecución, la última presentación sin decisión, misma versión y criterio, evidencia y un verificador distinto del registrador y del ejecutor. Las condiciones de verificación impiden solo la conformidad, no la devolución. `decisiones_entregable` guarda resultado o motivo y correcciones, versión, criterio y condiciones; es única por presentación.
- **Separación de funciones.** `EntregableProyectoPolicy::verificar` reutiliza `OperacionPolicy::revisarRecepcion` (revisor designado de M5) y excluye además al coordinador y a quien participó en el entregable (asignación, incluso retirada; actividad vinculada; registro o ejecución de cualquier presentación). No hay facultad automática por rol.
- **Integridad.** Claves compuestas: presentación → entregable del mismo proyecto, asignación del mismo entregable, contrato del proyecto y proveedor parte del contrato; decisión → presentación del mismo entregable; documento → versión existente de su garantía. Unicidad de `(entregable_id, numero)`, `presentacion_id`, tokens y rutas. Reglas de forma en base: CHECK con nombre en MySQL/Percona y disparadores equivalentes en SQLite para el tipo de presentación, el contenido de la decisión y las fechas de la garantía. Los modelos rechazan modificar o borrar hechos registrados. `down()` se niega si hay historia.
- **Relación con M5.** `ConformidadEntregablesProyecto` implementa `App\Contracts\Proyectos\ControlConformidadEntregables`, enlazada en `AppServiceProvider`; `RequisitosOrden`, `ConformidadOrden` y `DecidirRecepcion` dependen solo de la interfaz. El requisito `entregables_proyecto` forma parte de la ejecución (bloquea `SolicitarRecepcion`), se revalida en la decisión conforme global y su huella incluye presentaciones y decisiones. No se crea recepción M5 automática, no se habilita el cierre definitivo y M7 y M10 conservan sus controles.
- **Vigencia histórica.** Las condiciones se evalúan en el momento de presentar o verificar y se guardan como instantánea; no se recalculan con la fecha actual. Un contrato terminado o un proveedor desactivado después no anulan la conformidad.
- **Garantías.** `garantias_contrato` (código `GAR-000001`, tipo libre, cobertura, condiciones, fechas documentadas, versión), `versiones_garantia` (instantánea y motivo) y `documentos_garantia` (privados, ligados a versión, idempotentes). `GarantiaContratoPolicy`: registro con `contratos.gestionar` sobre contratos formalizados o terminados por Administrador o Supervisor del área y proceso; consulta y descarga con la consulta del contrato. `VigenciaGarantia` se calcula con la fecha civil; no implica validez jurídica ni movimiento financiero.
- **Seguridad y auditoría.** Rutas anidadas con `scopeBindings`, Form Requests con errores por campo, descargas autorizadas con `Cache-Control: private, no-store` y `nosniff`, `throttle:seguimiento` en decisiones. Auditoría `entregable.presentado`, `entregable.verificado` y eventos de garantía con identificadores, sin copiar resultados, coberturas ni contenido de archivos.
- **Pendiente institucional.** Autoridades de registro externo y verificación, revisión excepcional de conformidades, efecto de cambios contractuales posteriores, obligatoriedad y tipos de garantías y valor probatorio. M8.2 solo permite cambiar el estado contractual con la orden en borrador; M8.4 resiste el cambio si llega a producirse. Dependencias: M8.5 consolidará seguimiento y M10 verificará finanzas; validar restricciones y concurrencia en Percona 8.4 aislado.

## 29. M8.5 — Tickets, avance de entregables y seguimiento consolidado (pendiente de validación)

- **Asociación explícita.** `vinculos_ticket_proyecto` guarda ticket, proyecto, actor, fecha y token. `ticket_activo_id` es único y nullable: como máximo un proyecto vigente por ticket y las vinculaciones retiradas permanecen en la historia. CHECK en Percona o disparadores equivalentes en SQLite exigen que el ticket activo sea el de la fila. Rectificación y desvinculación exigen motivo y versión actual; la fila anterior se retira, nunca se borra. Se bloquean asociaciones con proyectos cancelados o finalizados y tickets ya derivados a correctivo. M7.3 también rechaza generar correctivo si hay asociación vigente.
- **Alcance y permisos.** Se exige coincidencia exacta de proceso, subárea y activo entre ticket y orden central del proyecto; es una regla conservadora hasta que se ratifique cómo relacionar reportes de alcance más amplio. La asociación la realiza un Administrador o Supervisor que gestione el ticket y pueda crear un proyecto en ese alcance; Operador y Auditor no asocian. La acción reautoriza tras bloquear el ticket y proyecto, compara la versión y registra auditoría solo con IDs y estados. Los enlaces y listas comprueban `TicketPolicy` y `ProyectoPolicy` por separado. Los textos originales, seguimientos y evidencias M7 quedan intactos.
- **Resolución M7.** Vincular no resuelve ni cierra. Para declarar conforme una resolución de ticket vinculado se requiere recepción M5 conforme y vigente de la orden del proyecto, sin exigir orden finalizada. La verificación guarda ID y huella de la recepción; una recepción invalidada vuelve a bloquear el cierre vigente del ticket. El revisor independiente no puede ser responsable del ticket, supervisor de la orden ni ejecutor de actividades o asignaciones del proyecto. El vínculo no crea recepción M5, autorización ni una segunda orden.
- **Control de incidencias M5.** `IncidenciasDeOrden` evalúa el conjunto completo de vínculos activos del proyecto, sin incluir tickets de otro proyecto por compartir proceso. Una consulta completa de cero vínculos cumple en el alcance expresamente modelado; un ticket abierto o reabierto bloquea; una asociación inconsistente o una verificación no íntegra es no verificable. El control se recalcula en servidor al intentar cerrar, por lo que una nueva incidencia o pérdida de vigencia cambia el resultado. Los detalles visibles no incluyen códigos de tickets ajenos. Los correctivos y las órdenes generales/preventivas conservan sus reglas previas. Cumplir M7 no habilita cierre: `FinanzasNoDisponibles` (M10) sigue bloqueando.
- **Cumplimiento de entregables.** `IndicadoresEntregablesProyecto` carga en lote los entregables activos de hitos activos y calcula `100 × conformes vigentes / total`; si el denominador es cero devuelve `null`. Cada entregable tiene el mismo peso; no se etiqueta como avance de obra ponderada. Pendiente, presentado, devuelto, conforme y vencido se calculan desde la última presentación, la decisión, la versión, el criterio y la fecha comprometida. Los hitos usan el mismo cociente, sin promediar porcentajes de hitos ni mutar su estado administrativo. La bandeja procesa los quince proyectos de la página con una consulta de entregables en lote.
- **Preparación en la bandeja.** `PreparacionModalidadProyecto::paraProyectos` evalúa en lote solo la página ya filtrada y autorizada (una consulta por colección: entregables, hitos y contratos) con las mismas reglas que `requisitos()`; `resumen()` deriva Cumplido, Bloqueado o No verificable con los requisitos faltantes. Un conjunto vacío nunca está listo, no hay porcentaje de preparación y no equivale a la autorización M5 ni cambia estados administrativos. Ficha y bandeja usan el mismo resumen.
- **Finanzas.** `IndicadoresFinancierosProyecto` permite que M10 aporte información verificada posteriormente; el adaptador actual devuelve porcentaje `null` y «Avance financiero no disponible — M10 pendiente». Valores de contratos son referencias documentales, nunca presupuesto, gasto, pago, saldo ni porcentaje financiero.
- **Decisiones pendientes.** Ratificar quién puede asociar, si un ticket puede cubrir varios proyectos o alcances no idénticos, criterios técnicos por tipo de ticket, ponderación de entregables, indicadores financieros y comportamiento ante cambios de alcance posteriores. Validar restricciones y contención concurrente en Percona 8.4 aislado; SQLite temporal no prueba esa concurrencia real.

## 30. M9.1 — Catálogo de recursos e inventario operativo (RF-072, RF-020; UX-42–44; pendiente de validación)

- **Reutilización.** No se crea una tabla paralela: `recursos` (M5 anterior, preservado en `ee80efc`) se amplía con la migración aditiva `2027_07_01_000001_ampliar_catalogo_recursos_m91.php`. `reservas_recursos` y las acciones de reserva, entrega, liberación y cancelación no cambian; se consideran preliminares hasta la revisión formal de M9.2, pero sus datos son reales y siguen descontando capacidad. Los recursos anteriores conservan código, área, datos y reservas; quedan sin proceso, subárea ni activo, con versión 1.
- **Modelo.** Columnas nuevas: `proceso_id`, `subarea_id`, `activo_id` (única), `observaciones`, `version`, `token_envio` (único), `inactivado_por_id`, `inactivado_at`, `motivo_inactivacion`. Claves simples restrictivas y compuestas `(subarea_id, proceso_id) → subareas(id, proceso_id)` y `(activo_id, proceso_id) → activos(id, proceso_id)`. Reglas por fila como CHECK con nombre en MySQL/Percona y disparadores BEFORE INSERT/UPDATE en SQLite (creados tras la reconstrucción de la tabla): capacidad ≥ 1; individual = 1 sin unidad; por cantidad con unidad; tipo y estado en listas cerradas; activo solo en individuales con proceso; subárea con proceso; versión ≥ 1; estado «inactivo» si y solo si existen actor, fecha y motivo. `down()` se niega si hay datos M9.1 (contexto, versión > 1, token, observaciones o inactivación).
- **Modalidad y capacidad.** Individual: unidad identificable, capacidad 1, opcionalmente representa un activo M3. Por cantidad: unidades equivalentes, capacidad entera de 1 a 1.000.000 y unidad de conteo o medida física (letras; se rechazan cifras, símbolos y monedas). No es dinero ni consumo: RF-078 sigue fuera de alcance. Categorías anteriores conservadas (incluida «materiales» como clasificación, sin descuento de inventario).
- **Recurso frente a activo M3.** M3 conserva identidad, ficha técnica y estado técnico; el recurso guarda solo la referencia. Con activo vinculado, marca/modelo y serie del recurso deben quedar vacíos y la ficha remite al activo (el enlace aparece solo a quien puede ver el activo). Un activo se representa como máximo por un recurso. El estado técnico del activo **no** bloquea reservas todavía (decisión pendiente).
- **Capacidad frente a disponibilidad; estado frente a ocupación.** `cantidad_total` es la capacidad. La disponibilidad se calcula siempre con las reservas vigentes reales (`OcupacionRecurso`), nunca se almacena. Estado administrativo: disponible, en mantenimiento, fuera de servicio (editables, heredados) e inactivo (solo con `InactivarRecurso`). No existe estado «reservado». Catálogo y ficha rotulan «Disponible ahora (calculado)» y advierten que las reservas son del módulo preliminar.
- **Contexto.** `ValidarContextoRecurso` (área custodiable → proceso del área, seleccionable por el actor → subárea activa del proceso → activo habilitado del mismo proceso, cuya subárea se toma o se exige). Bloqueos activo → proceso → subárea; los valores conservados que se inactivaron después no impiden editar otros campos. IDs ajenos e inexistentes producen el mismo mensaje. Decisión provisional: el proceso debe pertenecer al área custodio.
- **Acciones.** `ReglasRecurso` normaliza y valida también ante llamadas directas. `CrearRecurso`: autoriza, exige código institucional (1–20 caracteres, mayúsculas, único y permanente) y `token_envio`; un reenvío del mismo actor devuelve el recurso ya creado, otro actor recibe error. `ActualizarRecurso`: bloqueo del recurso, versión optimista (un reenvío idéntico con versión vieja es inocuo; cualquier otro cambio obsoleto se rechaza), código permanente, sin cambio de modalidad con reservas (incluidas históricas) y sin cambios de área/proceso/subárea/activo con reservas vigentes; conserva las reglas anteriores de capacidad comprometida y salida de servicio. `InactivarRecurso`: motivo de 10–1000 caracteres, versión, rechazo con reservas vigentes (pendientes o en uso, incluidas las vencidas sin liberar); no borra ni recurso ni reservas; reactivación no implementada.
- **Permisos.** Administrador: todo. Supervisor: recursos de sus áreas a cargo y, si el recurso tiene proceso, solo con asignación explícita vigente a ese proceso (ver, editar, inactivar, reservar). Operador: solo recursos con reservas de actividades bajo su responsabilidad; nunca gestiona. Auditor: consulta global e historial, sin acciones *(C-02: provisional del código; contradice D-02, alcance acordado por procesos asignados, ver `DECISIONES_D06_D12.md` §3.3)*. Inactivo: consulta e historial, sin edición, reserva ni nueva inactivación. Formularios con selectores filtrados por los mismos criterios; filtros con IDs ajenos no amplían el alcance; 404 para IDs inexistentes; sin ruta de eliminación.
- **Auditoría.** `recurso.creado`, `recurso.actualizado` (incluye cambios estructurales de contexto y versión) y `recurso.inactivado` (estado antes/después y versión). Valores solo para identificadores y estructura; observaciones, descripción, ubicación y motivo se registran como nombre de campo, no como texto. El historial de la ficha muestra códigos de proceso, subárea y activo.
- **Estrategia de reservas M9.2.** Se conserva `reservas_recursos` y el barrido de eventos del motor heredado. En [inicio, fin), las salidas se procesan antes de las entradas; la ocupación es el máximo simultáneo, no la suma de todas las reservas que intersectan. Las unidades en uso vencidas siguen ocupando hasta liberación formal. La consulta de disponibilidad por período es orientativa; `CrearReserva` vuelve a calcular bajo bloqueo en su transacción. La carrera real en Percona 8.4 sigue pendiente de un entorno aislado.
- **Integraciones pendientes.** M9.2: motor formal de reservas y conflictos (RF-073–075). M9.3–M9.4: entregas/devoluciones, mantenimiento del recurso y relación con estado técnico M3 (RF-076–077). Crear un recurso no crea reservas, órdenes ni habilita ejecución M5; el cierre definitivo M5 y el bloqueo M10 no cambian.
- **Convivencia con las reservas heredadas (revisión final M9.1).** Reglas verificadas con escenarios en SQLite temporal (reserva futura, en curso, entregada, uso vencido sin liberar, período terminado sin entrega, liberada y cancelada):
  - Capacidad: no baja de la máxima ocupación simultánea desde ahora (reservas que se cruzan y usos vencidos, que ocupan sin término); una reserva terminada sin entrega ya no ocupa capacidad futura porque no puede entregarse.
  - Modalidad: no cambia con ninguna reserva (también históricas). Área, proceso, activo y subárea: no cambian con reservas vigentes. Nombre, descripción y observaciones siempre se editan.
  - Mantenimiento, fuera de servicio e inactivación: se rechazan con cualquier reserva vigente (incluida la terminada sin entrega, que debe cancelarse con motivo); las liberadas y canceladas no impiden. Bloqueo conservador mínimo: el flujo completo de mantenimiento (RF-076) sigue pendiente de M9.3.
  - Ninguna acción cancela, libera ni mueve reservas automáticamente; la cancelación de órdenes y actividades M5 conserva su comportamiento (exige liberar lo entregado y cancela lo pendiente con motivo del sistema) y el cierre M5 sigue exigiendo cero reservas vigentes.
- **Activo M3 inhabilitado o no operativo.** El motor heredado solo comprobaba el estado administrativo del recurso. Corrección mínima: `Recurso::impedimentoTecnico()` y su uso en `CrearReserva` y en la entrega (`CambiarEstadoReserva::activar`) rechazan reservas nuevas y entregas si el activo vinculado está inhabilitado o su estado técnico no es «operativo» (en mantenimiento, averiado, fuera de servicio). Cancelar y liberar siguen permitidos; las reservas existentes se conservan y la ficha, el catálogo y el contador de disponibles lo muestran. No se crea un segundo motor de mantenimiento ni se modifica el estado del recurso. La lectura del activo en esas acciones es sin bloqueo para no invertir el orden de `GuardarActivo`; un cambio técnico simultáneo puede no verse en esa transacción, pero la entrega vuelve a comprobarlo.
- **Activo representado y M3.** `GuardarActivo` rechaza cambiar de proceso o subárea un activo representado por un recurso (antes la clave compuesta producía un error de base de datos y la subárea quedaba incoherente).
- **Orden de bloqueos.** Ver «M9.2 — Disponibilidad y reservas transaccionales» (orden único para reservas: operación → actividad → activo M3 → recurso → reservas).
- **Custodia y uso.** El área custodio administra el recurso; no significa necesariamente exclusividad de uso por el área. Hoy el motor heredado solo admite reservas de órdenes del área custodio; los préstamos entre áreas o procesos siguen pendientes de D-12 y no se implementan.- **Límites.** Probado en SQLite temporal (migración inicial, reversión vacía, reaplicación, restricciones, reversión protegida). Percona 8.4 no se ha probado: la sintaxis CHECK y las claves compuestas siguen el patrón de M5.1/M8.5, pero no se afirma compatibilidad. Decisiones sin ratificar: proceso obligatorio dentro del área custodio, bloqueo por estado técnico M3, reactivación, préstamos entre áreas/procesos (D-12), formato institucional del código, coexistencia de «en mantenimiento» con M6.

### M9.2 — Disponibilidad y reservas transaccionales

**Decisiones previas a la codificación (inspección del motor heredado y del avance parcial sin confirmar).**

- **Se conserva el motor heredado.** `reservas_recursos`, sus cuatro estados (`reservada`, `en_uso`, `liberada`, `cancelada`), `OcupacionRecurso` (barrido de eventos con salidas antes que entradas en el mismo instante) y las acciones `CrearReserva` y `CambiarEstadoReserva` ya implementan correctamente períodos semiabiertos, máximo simultáneo (no suma ingenua), ocupación indefinida de entregas vencidas sin liberar, validación de orden/actividad/área/proceso/período y el bloqueo del cierre M5. No se crea un motor paralelo ni un campo manual de ocupación.
- **Orden de bloqueos corregido.** El avance parcial bloqueaba activo → operación, pero `ActualizarOperacion` (vía `ResolverContextoOperacion`) y `GuardarIntervencion` bloquean operación → activo: una orden y un recurso que comparten activo podían interbloquearse. Orden único para crear, entregar, liberar y cancelar reservas: **operación → actividad → activo M3 → recurso → reservas**. Es compatible con M5/M6 (operación → activo), con `ActualizarRecurso` (activo → recurso → reservas), con la cancelación de órdenes (operación → actividades → recursos → reservas) y con la inactivación (recurso → reservas). El activo se identifica con una lectura sin bloqueo, se bloquea antes que el recurso y, tras bloquear el recurso, se comprueba que el vínculo no cambió; si cambió, se rechaza con mensaje (sin reintentos automáticos). Así se corrige la lectura técnica sin bloqueo de M9.1. Inversión preexistente que no introduce M9.2: `GuardarActivo` bloquea activo → órdenes solo al cambiar de proceso, opuesto a `ActualizarOperacion`; queda para la verificación en Percona.
- **Idempotencia.** Token UUID por formulario (normalizado en minúsculas, único en base, nulo en filas heredadas) y huella SHA-256 del contenido (recurso, orden, actividad, cantidad e instantes UTC). Un reintento del mismo actor con la misma huella devuelve la reserva existente sin crear otra; otro actor, recurso o contenido se rechaza sin revelar la reserva. La carrera entre conexiones la resuelve la fila bloqueada del recurso y, en último término, la unicidad del token. Tras un error de token o de versión el formulario se renueva (un token o una versión obsoletos no deben quedar fijados en el formulario).
- **Formularios obsoletos.** La versión del recurso viaja en el formulario; si el recurso cambió (capacidad, estado, contexto) se rechaza con «Actualiza la página». La capacidad se recalcula siempre bajo bloqueo, aunque la versión coincida.
- **Disponibilidad por período.** `DisponibilidadRecurso` devuelve capacidad, máxima ocupación concurrente, disponibilidad mínima en el período, estado administrativo, restricción técnica M3, si es reservable y el motivo; marca «No verificable» si los datos son incoherentes (p. ej., ocupación registrada mayor que la capacidad o capacidad inválida). Es orientativa: la Action vuelve a calcular dentro de la transacción. El catálogo conserva su consulta por período existente.
- **Permisos.** Se conserva la matriz vigente: Administrador global sujeto a todas las validaciones (orden del área custodio, estado, período, capacidad); Supervisor en sus áreas con proceso asignado; Operador sin facultad de reservar (no tiene `recursos.gestionar`; ampliarla sería un cambio de alcance pendiente de decisión); Auditor solo consulta.
- **Migración aditiva y endurecimiento.** Token, huella e índice de período; restricciones de cantidad positiva, inicio anterior al fin, estado conocido y token/huella conjuntos. Antes de añadir restricciones la migración cuenta las filas heredadas incoherentes y se detiene con un mensaje claro sin modificar datos, en vez de fallar con un error opaco de base de datos (o, en SQLite, dejar filas que ningún cambio de estado posterior podría guardar).
- **Fuera de alcance.** RF-075–077 conservan los controles heredados (entrega dentro del período con autorización M5, bloqueo de mantenimiento con compromisos, cancelación con la orden); su desarrollo integral es M9.3/M9.4. RF-078 queda fuera.
- **Concurrencia real.** Docker Desktop está instalado pero su servicio no está en ejecución y no hay MySQL/Percona local. Iniciar servicios o descargar imágenes requiere autorización: la prueba en Percona 8.4 aislado queda pendiente y RF-073 no se declara certificado para producción.

**Resultado de la implementación M9.2.**

- **Períodos.** `[inicio, fin)` en UTC; la hora local de la interfaz se convierte con `Operacion::ZONA` en el FormRequest y la acción recibe instantes UTC. HTTP (`after:inicio`) y la acción (`inicio < fin`, período no vencido, dentro de la orden y de la actividad) aplican el mismo criterio. Contiguas (08–10 y 10–12) no se solapan; 08–10 y 09:59–12 sí.
- **Capacidad.** Individual: capacidad 1, cantidad 1. Por cantidad: la máxima ocupación simultánea del período (barrido de eventos, salidas antes que entradas en el mismo instante) más lo pedido no supera la capacidad. Verificado con los ejemplos A (rechazo por 11), B (contiguas de 6) y C (4 sobre 6+6 consecutivas), bloques alternados y solapes parciales.
- **Estados de reserva.** `reservada` (pendiente; vigente durante su período), `en_uso` (entregada; ocupa hasta liberación formal aunque venza), `liberada` y `cancelada` (historia sin ocupación). «Vencida sin entrega» es una `reservada` con período terminado: no ocupa el futuro porque ya no puede entregarse, pero sigue vigente hasta cancelarse con motivo (bloquea inactivación, mantenimiento y cierre M5). «Uso vencido» es una `en_uso` con período terminado: ocupa sin término, se muestra en rojo en ficha y catálogo y los conflictos la nombran. Nada se libera ni se cancela automáticamente.
- **Reserva frente a entrega.** Reservar compromete capacidad para planificar (orden en borrador, planificada o en ejecución); no autoriza técnicamente la orden ni la inicia. Entregar exige orden en ejecución, autorización M5 vigente, recurso disponible, activo M3 operativo, momento dentro del período y unidades libres.
- **M5.** Orden obligatoria del área custodio con proceso al alcance del actor; actividad opcional de esa misma orden, no terminal; estado admitido; período dentro de la planificación. IDs inexistentes o ajenos se rechazan con el mismo mensaje que no revela la orden.
- **M3.** El activo vinculado se bloquea antes que el recurso y su estado se lee de la fila bloqueada (corrige la lectura sin bloqueo de M9.1). Inactivo, averiado, en mantenimiento o fuera de servicio impiden reservas y entregas.
- **Idempotencia.** Ver decisiones. Mensaje «La reserva … ya estaba registrada con estos datos: no se creó otra». Campos ocultos alterados reciben un mensaje sin nombres técnicos.
- **Disponibilidad.** Consulta en la ficha (y enlace «Consultar» desde el catálogo filtrado por período) con capacidad, máximo simultáneo, disponible en todo el período, estado administrativo, restricción técnica, motivo y aviso de que no reserva nada; «No verificable» ante datos incoherentes, también en el catálogo.
- **Permisos.** Rutas y acciones: Operador, Auditor, supervisor de otra área, supervisión revocada y cuenta inactiva no reservan (403 o redirección al acceso); reservas de otro recurso responden 404; la cancelación de una reserva de otra área, 403.
- **Auditoría.** Un evento `recurso.reserva_creada` por reserva real (no por reintentos ni rechazos), con identificadores, cantidad y período; sin token ni huella.
- **Pruebas.** `tests/Feature/Recursos/MotorReservasM92Test.php` (20 pruebas) más las históricas de reservas, catálogo M9.1, M3, M5–M8 y cierre M10. Las «carreras» de SQLite se simulan intercalando escrituras entre las lecturas de la transacción (cambio técnico, vínculo y capacidad): prueban la revalidación con datos actuales, no el comportamiento de bloqueos entre conexiones. Playwright sobre SQLite temporal: 28 pasos del recorrido M9.2.
- **Pendiente de Percona 8.4 aislado** (requiere autorización para iniciar Docker Desktop y usar una imagen desechable): dos conexiones reales que reservan el mismo período (individual y por cantidad), contiguas, cambio concurrente de capacidad y de estado técnico, entrega concurrente, doble solicitud con el mismo token (unicidad + captura de `UniqueConstraintViolationException`), deadlocks (incluida la inversión preexistente `GuardarActivo` ↔ `ActualizarOperacion`), tiempos de espera de bloqueo y ausencia de reservas parciales. Sin esa prueba, RF-073 no está certificado para producción. No hay reintentos automáticos ante interbloqueo: la transacción revertida se informa como error.
- **Decisiones sin ratificar.** D-12 (préstamos entre áreas), facultad de reservar para el Operador, política de uso vencido (avisos o escalamiento), reprogramación de reservas, mantenimiento de recursos comprometidos (RF-076, M9.3) y entregas/devoluciones completas (RF-075, M9.3).

### M9.3 — Entrega, devolución, liberación y mantenimiento de recursos

**Diagnóstico de lo heredado.** `reservas_recursos` ya registraba quién entregó y cuándo (`activada_por_id`, `activada_at`) y quién liberó y cuándo (`liberada_por_id`, `liberada_at`), pero no quién recibió, cuánto se devolvió, cuánto queda pendiente ni el historial de movimientos (solo la bitácora). La entrega era de toda la cantidad y la liberación, todo o nada.

**Decisiones.**

- **Cuatro estados sin cambios.** Reserva ≠ entrega ≠ devolución ≠ liberación: `reservada → en_uso` (entrega), `en_uso → liberada` (devolución total), `reservada → cancelada` (con motivo). Una devolución parcial no es un estado: la reserva sigue `en_uso` con `cantidad_devuelta > 0`. No hay transiciones por fecha.
- **Migración aditiva `2027_07_03_000001_movimientos_reservas_m93`.** `reservas_recursos.cantidad_devuelta` (0 por defecto, sin backfill) y tabla `movimientos_reserva` (entrega/devolución, cantidad, `pendiente_despues`, actor, responsable, `ocurrido_at` del servidor, observaciones, token UUID único y huella). Una sola entrega por reserva (`reserva_entregada_id` único). La terna reserva–recurso–orden se ata por clave foránea compuesta. CHECK en MySQL y triggers en SQLite: devuelto ≤ cantidad; solo `en_uso`/`liberada` tienen devoluciones; en uso siempre queda ≥ 1 pendiente. En SQLite, un trigger impide borrar movimientos. `down()` se niega si hay movimientos o devoluciones.
- **Entrega.** Toda la cantidad reservada, una vez, dentro de `[inicio, fin)` con la hora del servidor (07:59 se rechaza para un inicio a las 08:00; exactamente en el fin también). Exige orden en ejecución con autorización M5 vigente, actividad no terminada, recurso habilitado, activo M3 operativo y unidades físicamente libres (incluidos usos vencidos sin devolver). Receptor obligatorio según `ResponsablesReserva`: supervisor de la orden o responsable de una actividad abierta de ella (de la actividad de la reserva, si la tiene), con cuenta activa, rol distinto de Auditor y proceso al alcance. Es una regla provisional restrictiva hasta que exista una política de custodia. La fecha y el actor no se aceptan del formulario.
- **Devolución.** Total o parcial, sin superar lo pendiente; enteros positivos; individual = 1. Quien registra es quien recibe la devolución; `responsable_id` indica quién devuelve (el receptor de la entrega, aunque después se haya desactivado, u otro responsable autorizado). Se admite después del fin (devolución tardía, identificada en el historial). Al llegar a 0 pendientes, la reserva queda `liberada` con `liberada_por/at`. Nunca se borra la reserva ni sus movimientos.
- **Liberar (flujo heredado).** La interfaz ya no lo ofrece; la ruta se conserva solo para regularizar reservas en uso anteriores a M9.3 (sin movimiento de entrega): registra una devolución total documentada de lo pendiente, con quien devuelve nulo porque el dato no existe. Con una entrega M9.3, o con devoluciones parciales, se rechaza (ruta y acción): ninguna entrega nueva se libera sin una devolución registrada con el formulario (cantidad, quién devuelve y token). Las reservas anteriores a M9.3 se muestran con indicadores de «dato histórico» y una en uso heredada también puede regularizarse con el formulario de devolución. Las liberadas o canceladas heredadas no reciben movimientos.
- **Ocupación tras movimientos (criterio conservador).** Dentro de `[inicio, fin)` la reserva compromete su cantidad completa aunque haya devoluciones parciales: una devolución parcial no amplía la disponibilidad del período. Tras el fin, si sigue en uso, ocupa sin término solo lo pendiente. `Reserva::tramosOcupados` alimenta el barrido de eventos; `enUso`/`entregadas` cuentan lo pendiente; el SQL agregado del catálogo aplica `cantidad − cantidad_devuelta` a los usos vencidos.
- **Seguimiento sin cron.** `SeguimientoReservas` clasifica al consultar: próximas (24 h), en período sin entregar, terminadas sin entrega, entregadas en plazo, entregadas con plazo vencido, con devolución parcial y devueltas. Solo avisa: no libera, no cancela, no penaliza ni calcula costos.
- **Mantenimiento y fuera de servicio (RF-076).** Siguen bloqueados mientras haya reservas pendientes o unidades en uso (incluidas las devoluciones parciales); el mensaje nombra las reservas y pide cancelarlas con motivo o registrar su devolución. Nada se cancela por cambiar el estado, y la inactivación aplica el mismo bloqueo. M6 sigue administrando el mantenimiento técnico de activos; no hay excepción de emergencia sin política.
- **M5.** Entregar no inicia la orden ni la actividad; devolver no cierra actividades. El cierre técnico (`RequisitosOrden`) sigue exigiendo que no quede nada en uso, y una devolución parcial lo mantiene bloqueado. El cierre financiero no cambia.
- **Concurrencia.** Orden: operación → actividad → activo M3 → recurso → reserva → movimientos. Token por movimiento: un reenvío idéntico devuelve el movimiento existente; el mismo token con otro contenido se rechaza; la unicidad resuelve carreras entre conexiones.
- **Permisos.** `gestiona` del recurso más `activar`/`liberar` de la reserva: Administrador (sin saltarse reglas) y Supervisor del área con proceso asignado. El Operador queda en solo lectura para entregas y devoluciones (regla restrictiva pendiente de ratificar); el Auditor, solo lectura. Las reservas de otro recurso responden 404; los formularios forjados de roles sin permiso, 403.
- **Auditoría.** `recurso.reserva_activada`, `recurso.reserva_devuelta_parcial` y `recurso.reserva_liberada` con `movimiento_id`, cantidad, pendiente y `responsable_id`; nunca el token, la huella ni las observaciones.

**Pendiente tras M9.3 y decisiones.** Política institucional de custodia y receptores, facultad del Operador, escalamiento de usos vencidos, devolución con daño o pérdida (sin multas ni costos: M10) y concurrencia real en Percona 8.4. RF-077 se completa en M9.4.

### M9.4 — Integración de reservas con cancelaciones, órdenes y cierre técnico M5

Implementado localmente, pendiente de validación. Sin migraciones, sin un segundo sistema de órdenes ni otro motor de reservas: reutiliza `CambiarEstadoOperacion`, `CambiarEstadoActividad`, `CambiarEstadoReserva::marcarCancelada` y `BloquearReservas`.

- **Flujo (una transacción).** Bloquear la orden (y la actividad) → reautorizar → validar M9 (`CancelarReservasPendientes::verificarOperacion`/`verificarActividad`) → cancelar actividades (si es la orden) → cambiar el estado M5 y registrar la transición → cancelar las reservas no entregadas con la referencia de esa transición → auditar. Un rechazo deshace todo. M9 no llama de vuelta a M5.
- **Bloqueo.** Cualquier reserva «en uso» de la orden (o, para una actividad, solo de esa actividad) impide cancelar: entregas M9.3 con unidades pendientes, devoluciones parciales y reservas heredadas sin movimientos. Mensajes: «No se puede cancelar la orden/actividad porque existen recursos entregados pendientes de devolución», con código y cantidad pendiente solo de los recursos que la cuenta puede consultar; los demás se cuentan sin detalles. No se inventan devoluciones ni se libera capacidad: hay que registrar la devolución (M9.3).
- **Cancelación de reservas.** Las «reservadas» (futuras, en curso sin entregar o con período vencido sin entrega) pasan a «cancelada» con actor, fecha y motivo fijo del sistema («Cancelada junto con la operación/actividad …»); período, cantidad y recurso se conservan. Liberadas y canceladas no se tocan ni se reauditan. Cancelar una actividad no afecta a las reservas de otras actividades ni a las de la orden sin actividad.
- **Idempotencia.** Repetir la cancelación de una orden o actividad ya cancelada responde «ya estaba cancelada: no se registraron cambios» a quien la gestiona (`confirmarCancelacion` en `OperacionPolicy`/`ActividadPolicy`), sin transición, auditoría ni cambio de motivos; el resto recibe 403 como antes.
- **Auditoría.** `recurso.reserva_cancelada` añade `origen_cancelacion` (`operacion`/`actividad`), `transicion_id` y `actividad_id`; el motivo libre nunca se copia (queda en la transición M5).
- **Bloqueos.** `BloquearReservas` sigue ahora el orden global completo: operación → actividad → activo M3 (por id) → recurso → reservas, y pide reintentar si el vínculo recurso–activo cambió. La inversión heredada `GuardarActivo` (activo → órdenes) frente a `ActualizarOperacion`/`CrearReserva` (orden → activo) no interviene en la cancelación, que no bloquea activos antes que la orden; queda documentada sin cambios.
- **Cierre técnico M5.** `RequisitosOrden::recursos` (todas las reservas, sin paginar) bloquea con reservadas (futuras, en curso o vencidas sin entrega), entregadas, parciales y heredadas en uso, y explica que falta registrar la devolución. Devolver no es recepción técnica ni cierra M6/M7/M8; el control financiero M10 sigue bloqueando.
- **Interfaz.** El detalle de la orden muestra los totales de reservas comprometidas y con unidades pendientes (todas, no solo las visibles), la cantidad pendiente y las devoluciones parciales de cada reserva, y cuáles se cancelarían. La confirmación de cancelación (orden y actividad) avisa cuántas reservas se cancelarán o, si hay entregas pendientes, muestra el bloqueo en lugar del formulario (`x-recursos.aviso-cancelacion`, consulta `ImpactoCancelacion`).
- **Privacidad.** Integridad y presentación se separan: cancelación y cierre evalúan todas las reservas; el detalle de la orden solo individualiza (código, recurso, enlace, cantidad) las de recursos que la cuenta puede consultar según `RecursoPolicy::view`, y las demás solo cuentan en los totales con una nota genérica. Si el bloqueo se debe a recursos no autorizados, el mensaje es genérico, sin códigos ni cantidades. Consultar la orden no concede gestión del recurso.
- **Regresiones.** No cancela planes preventivos ni ocurrencias M6, no toca tickets ni vínculos M7, ni contratos, hitos, entregables o conformidades M8, ni movimientos de reserva (prueba de tablas escritas).

Pendiente: concurrencia real en Percona 8.4 (RF-073 no certificado; las carreras se simulan en SQLite), y las decisiones de M9.3.

### M10.1 — Presupuestos, partidas y autorización presupuestaria

Implementado localmente, pendiente de validación. La migración aditiva `2027_08_01_000001_crear_presupuestos_m101` no se ha ejecutado sobre datos existentes, y su `down()` se niega si hay presupuestos o catálogos. No hay motor de aprobación propio: se reutilizan `solicitudes_autorizacion`, `DecidirAutorizacion`, `aprobadores_area` y `OperacionPolicy::decidirAutorizacion`.

- **Modelo.**
  - `monedas` (código ISO 4217, activo) y `categorias_presupuestarias` (código, nombre, activo): catálogos del Administrador, sin datos sembrados.
  - `presupuestos`: orden única, moneda, autor, token y huella de envío.
  - `versiones_presupuesto`: número único por presupuesto, estado, `total_estimado`, justificación, versión base, datos de presentación y `solicitud_autorizacion_id` única.
  - `partidas_presupuesto`: categoría, concepto, cantidad, unidad, precio unitario, importe, orden y token.
  - Estado, versión vigente y monto autorizado se derivan de las versiones, sin columnas duplicadas. Las partidas son la fuente de verdad: `total_estimado` siempre se recalcula a partir de ellas.
- **Precisión.** `App\Support\Presupuestos\Dinero` valida texto decimal estricto y calcula con `BigDecimal`: cantidad con 3 decimales, precio con 4, importe y total con 2 (HALF_UP). SQLite guarda DECIMAL con afinidad numérica y el valor se normaliza al leer; Percona lo guarda exacto.
- **Estados.** borrador → presentada → aprobada | devuelta | rechazada. Solo puede haber una versión abierta (borrador o presentada). Una versión nueva copia las partidas de la última decidida. La versión autorizada es la aprobada de mayor número.
- **Acciones** (`app/Actions/Presupuestos`): `CrearPresupuesto`, `GuardarPartida`, `EliminarPartida`, `EditarBorrador`, `PresentarPresupuesto`, `CrearVersionPresupuesto` y `GestionarCatalogoPresupuestario`. `BloquearPresupuesto` aplica el orden de bloqueo **operación → presupuesto → versión → partidas → catálogos → solicitud**, compatible con M5, y reautoriza sobre la orden bloqueada.
- **Autorización.**
  - `PresentarPresupuesto` crea la solicitud `presupuestaria` con alcance (moneda, partidas, total) y huella SHA-256 (`AutorizacionPresupuestaria`).
  - `DecidirAutorizacion` distingue el tipo de solicitud. En la presupuestaria bloquea presupuesto y versión antes de la solicitud y compara la huella de la versión. También impide decidir a quien la preparó o presentó, y fija el estado de la versión en la misma transacción.
  - El panel técnico de la orden solo muestra solicitudes técnicas, y `TipoAutorizacion::habilitada()` sigue impidiendo solicitar la presupuestaria desde él.
- **Requisito de inicio.** `AutorizacionOrden::impedimentoParaIniciar` exige la autorización técnica y, si existe presupuesto, una versión aprobada (`AutorizacionPresupuestaria::impedimentoParaIniciar`). Continuar, revisar y cerrar no cambian.
  - Basta con que exista alguna versión aprobada: una versión posterior propuesta, devuelta o rechazada no suspende la autorización anterior (regla provisional hasta D-05).
  - El estado «aprobada» es irreversible (lo impone un trigger), así que la comprobación no necesita bloquear el presupuesto: una decisión concurrente solo puede añadir aprobaciones, nunca retirarlas.
- **Permisos.**
  - Permisos nuevos, definidos como Gates: `presupuestos.consultar` (todos los roles salvo Operador), `presupuestos.gestionar` (Administrador y Supervisor) y `presupuestos.administrar` (Administrador).
  - `OperacionPolicy::verPresupuesto` y `gestionarPresupuesto` combinan el permiso con el alcance de la orden (área y proceso).
  - Aprobar usa `operaciones.autorizar` con designación explícita.
- **Integridad SQL.**
  - Unicidad de orden, número de versión, solicitud y tokens.
  - Rangos y estados: CHECK en MySQL/Percona y triggers en SQLite.
  - Triggers de inmutabilidad: las partidas solo se insertan, editan o borran en un borrador; una versión decidida no cambia de estado ni de total; ninguna versión se borra.
- **Idempotencia.** Crear, añadir partida y crear versión llevan un token UUID. El mismo token con el mismo contenido devuelve lo ya creado; con otro contenido se rechaza. Presentar dos veces la misma versión devuelve su solicitud.
- **Auditoría** (`entidad_tipo` = `presupuesto` o `catalogo_presupuestario`).
  - Eventos: creado, borrador_editado, partida_agregada, partida_editada, partida_eliminada, presentado, aprobado, devuelto, rechazado, version_creada y version_autorizada_cambiada.
  - Registran identificadores, números, estados e importes exactos; nunca justificaciones, conceptos ni observaciones.
  - La solicitud y la decisión también quedan en la auditoría de la orden.
- **M6/M8.** No hay presupuestos paralelos: el plan preventivo y el proyecto enlazan al presupuesto de su orden. El valor de los contratos M8 sigue siendo informativo, y hitos, entregables, conformidades y garantías no cambian.
- **Interfaz (UX-45).** `/operaciones/{id}/presupuesto` reúne:
  - un resumen: orden, proyecto o plan, moneda, estimado, aprobado, comprometido (real desde M10.2), estado, versión, última actualización y responsable;
  - la tabla de partidas con su fila de total;
  - formularios con los errores junto a cada campo;
  - la decisión para el aprobador;
  - el historial de versiones.

  El detalle de la orden muestra un resumen y el enlace solo a quien puede consultar el presupuesto.

Pendiente: D-04/D-05 (obligatoriedad del presupuesto, umbrales, aprobadores económicos distintos de los técnicos y consulta del Operador), certificar la concurrencia en Percona 8.4, validar institucionalmente M10.3–M10.4 y definir la autoridad para confirmar el cierre M10.5.

### M10.2 — Compromisos económicos, contratos y disponibilidad presupuestaria

Implementado localmente, pendiente de validación. La migración aditiva `2027_08_15_000001_crear_compromisos_m102` solo crea tablas: no genera compromisos para contratos existentes ni se ha ejecutado sobre datos reales. Su `down()` se niega si hay compromisos. No hay un segundo presupuesto ni un segundo registro contractual.

- **Modelo.**
  - `compromisos_presupuestarios`: código `COM-AAAA-NNNNN` único; orden, presupuesto y moneda del presupuesto; partida y contrato M8 opcionales, con la versión contractual al vincularlo; concepto y referencia; `importe_original` inmutable e `importe_vigente` DECIMAL(15,2); estado; responsable; `version_autorizada_id` aplicada al activar o incrementar; token y huella de envío; datos de activación y cierre (fecha, actor y motivo).
  - `movimientos_compromiso`: tipo (creacion, activacion, incremento, reduccion, liberacion, cancelacion, vinculo_contrato), importe del movimiento, importe resultante, versión autorizada, motivo, actor, token y huella. Es el historial inmutable: el importe vigente puede reconstruirse a partir de él.
  - Un gasto M10.3 puede referenciar `compromiso_presupuestario_id` y la partida aplicable; un pago M10.4 liquida un gasto confirmado sin reducir el compromiso.
- **Estados** (`EstadoCompromiso`): propuesto → activo | cancelado; activo → activo (ajustes) | liberado | cancelado. Liberado y cancelado son definitivos con vigente 0. Lo imponen la acción y un trigger.
- **Fuente única** (`DisponibilidadPresupuestaria`):
  - estimado = la versión vigente;
  - autorizado = la última aprobada;
  - comprometido = Σ vigente de los activos;
  - disponible = autorizado − comprometido.
  - Gasto real se calcula aparte desde gastos confirmados vigentes (M10.3); pagado, desde pagos registrados (M10.4).
- **Acciones** (`app/Actions/Presupuestos`): `CrearCompromiso`, `ActivarCompromiso`, `AjustarCompromiso`, `CerrarCompromiso`, `VincularContratoCompromiso` y `CompromisosDeOperacion` (cancelación de la orden), con las reglas comunes en `ServicioCompromisos`.
  - Orden de bloqueo: **operación → presupuesto → versión autorizada (lectura; las aprobadas son inmutables) → contrato M8 → compromiso → compromisos activos del presupuesto → solicitud**.
  - Bloquear el presupuesto serializa toda operación que consume disponibilidad. `DecidirAutorizacion` usa la misma secuencia (operación → presupuesto → versión → compromisos → solicitud).
  - La cancelación de la orden sigue la secuencia operación → actividades → reservas → presupuesto → compromisos.
  - En M8, `GestionContratos::actualizar` sigue contrato → compromisos.
  - Las escrituras de estado son condicionales (`WHERE estado = …`).
- **Límite.**
  - Activar o incrementar recalcula el comprometido con las filas bloqueadas y rechaza si supera el autorizado, también para el Administrador.
  - `DecidirAutorizacion` rechaza aprobar una versión con total menor que el comprometido activo antes de escribir la decisión, así que la solicitud queda pendiente y la versión autorizada anterior se conserva.
  - Carreras A–E:
    - A: dos activaciones de 7 000 sobre 10 000;
    - B: un incremento frente a la aprobación de una versión menor;
    - C: una doble activación;
    - D: una cancelación frente a un ajuste;
    - E: la cancelación de la orden frente a una activación.
  - Las resuelven el bloqueo del presupuesto o de la orden, la revalidación y la escritura condicional. En SQLite se verificaron como secuencias; en Percona falta la prueba con conexiones simultáneas.
- **Contratos M8.**
  - El vínculo sigue la ruta contrato → proyecto → `proyectos.operacion_id`, de modo que el contrato debe ser de la misma orden.
  - La moneda del contrato (`char(3)` libre) debe ser igual a `monedas.codigo` del presupuesto.
  - Estados admitidos: borrador o formalizado para proponer. Para activar o incrementar, se admite el formalizado o el borrador con documento contractual de su versión actual. Esto permite reservar presupuesto antes de formalizar; no constituye aprobación contractual.
  - Σ (propuestos + activos) ≤ valor nominal.
  - El valor del contrato no entra en el comprometido.
  - Con compromisos vinculados, el contrato no baja su valor por debajo de lo asignado ni cambia de moneda. Una adenda devuelve el contrato a borrador sin modificar silenciosamente el compromiso activo.
  - Si la orden ya tiene presupuesto, formalizar exige compromisos activos de ese presupuesto por el valor nominal exacto del contrato. La transición bloquea operación, presupuesto y contrato en ese orden. Los contratos históricos no generan compromisos retroactivos; si después se registra un presupuesto, el inicio de ejecución exige cubrir los contratos formalizados de la orden.
  - No se admite reducir, liberar ni cancelar un compromiso contractual activo por un motivo de texto, aunque el contrato figure terminado o cancelado: M8 no acredita qué parte de la obligación dejó de ser exigible. Los compromisos no contractuales conservan su liberación autorizada. La decisión formal y la evidencia para liberar obligaciones contractuales quedan pendientes de política institucional.
- **Cancelación M5.** `CompromisosDeOperacion::verificarCancelacion` rechaza cancelar la orden si hay compromisos activos. Los propuestos se cancelan junto con la orden, con un motivo fijo. Las reservas M9.4 no cambian.
- **Idempotencia.**
  - Creación: el token es único en `compromisos_presupuestarios`, y su huella cubre la orden, el importe, el concepto, la referencia, la partida y el contrato.
  - Operaciones: el token es único en `movimientos_compromiso`, con una huella por tipo, compromiso y contenido.
  - Un mismo token con otro contenido, otro compromiso, otra orden u otro responsable se rechaza.
- **Integridad SQL.**
  - CHECK en MySQL/Percona y triggers en SQLite: importes > 0 o ≥ 0; estados permitidos; vigente 0 en liberado/cancelado; vigente = original en propuesto; vigente > 0 en activo.
  - Triggers que prohíben cambiar el original, la orden o el presupuesto, reabrir un estado terminal y editar o borrar compromisos o movimientos.
  - Las claves foráneas usan `restrict`, y hay índices por presupuesto/estado, contrato/estado y orden/estado.
- **Auditoría** (`entidad_tipo` = `compromiso`).
  - Eventos: `compromiso.creado`, `.activado`, `.incrementado`, `.reducido`, `.liberado`, `.cancelado` y `.contrato_vinculado`.
  - Registran identificadores, estados, importes exactos y la versión aplicada; nunca concepto, referencia ni motivos, que quedan en el movimiento.
  - Los intentos rechazados no se auditan; la política existente solo registra los cambios confirmados.
- **Permisos.** Rutas `can:presupuestos.gestionar`, con `CompromisoSolicitud`/`BloquearPresupuesto` → `gestionarPresupuesto` sobre la orden bloqueada. Consultar usa `verPresupuesto`, también en `contratos.show`.
- **Interfaz (UX-45).** El resumen muestra comprometido activo, disponible, gasto y pagado («No disponible»). La sección «Compromisos económicos» incluye:
  - la explicación de que comprometido ≠ gastado ≠ pagado;
  - una tabla con código, concepto, partida, contrato, original, vigente, estado, fecha y responsable;
  - por compromiso, un bloque `<details>` con el historial y las acciones (activar, ajustar, liberar o cancelar, vincular);
  - el formulario de alta.

  Los errores van en su propia bolsa (`compromiso`) junto al formulario de origen.

Pendiente:
- certificar las carreras A–E en Percona 8.4;
- una política institucional de excepciones al límite y un procedimiento verificable para liberar obligaciones contractuales, incluso tras terminación o adenda;
- definir si todo contrato nuevo requiere presupuesto: por D-05, un proyecto sin presupuesto conserva la formalización documental de M8, pero no obtiene por ello autorización económica ni cierre financiero;
- límites por partida, si negocio los requiere;
- aprobadores económicos (D-04/D-05);
- M10.4 registra pagos y M10.5 calcula la conciliación y admite solicitudes, pero el cierre confirmado espera autoridad institucional. Un compromiso activo con gasto confirmado no se libera por completo; falta la política de liquidación parcial y liberación del remanente.

### M10.3 — Gastos reales y comprobantes (RF-082, UX-46)

Implementación local pendiente de validación institucional. La migración aditiva `2027_09_01_000001_crear_gastos_m103` crea `gastos`, `comprobantes_gasto` y `movimientos_gasto`; no migra ni modifica presupuestos o compromisos históricos. Su reversión rechaza la pérdida de gastos registrados.

- **Hechos separados.** La orden M5 es el contexto económico único. El presupuesto autorizado y los compromisos M10.2 no cambian al crear, confirmar o anular un gasto. `GastosReales` suma importes DECIMAL confirmados, sin float y por moneda del presupuesto; excluye borradores y anulados. Pagado continúa «No disponible» y `FinanzasNoDisponibles` conserva el bloqueo de cierre M10.5. El valor contractual M8 no es gasto ni pago.
- **Estados.** Borrador editable → confirmado como costo incurrido → anulado con motivo e historial. Confirmar exige fecha ya ocurrida, comprobante privado, compromiso activo de la misma orden, moneda y partida compatibles, y que el gasto neto imputado no exceda el importe vigente del compromiso. El gasto sin compromiso puede prepararse como borrador, pero no confirmarse. No se generan compromisos ni aprobaciones automáticamente. Corregir un confirmado requiere anularlo y crear otro borrador vinculado, conservando el contexto económico y la evidencia anterior.
- **Partidas y contratos.** La partida pertenece a una versión aprobada del presupuesto de la orden; la partida del compromiso, cuando existe, gobierna la imputación (sin partida indicada, el gasto hereda la del compromiso). Un compromiso liberado o cancelado no se imputa ni en borrador; un contrato cancelado no respalda la confirmación de costos nuevos. La referencia contractual se deriva del compromiso, cuya relación proyecto→orden y moneda se revalida. Ni entregables conformes ni intervenciones ni tickets originan gastos automáticamente. M6, M7 y M8 consultan el costo de su orden compartida, sin copiar importes.
- **Comprobantes.** PDF/JPG/PNG hasta 10 MB, MIME real detectado por firma del contenido (`finfo`, no el declarado por el cliente) y coherente con la extensión, ruta generada con extensión canónica, nombre original saneado (sin directorios ni caracteres de control), hash SHA256 y disco privado. Descarga por ruta autenticada y `verPresupuesto` del objeto concreto, siempre como adjunto, con el MIME verificado, `nosniff` y sin caché. No hay URL pública. Las filas y archivos históricos no se sobrescriben; la carga compensa un fallo de escritura SQL eliminando el archivo recién escrito. Si el proceso se interrumpe entre la escritura y el commit puede quedar un archivo sin fila: no es accesible y se identifica comparando el disco con `comprobantes_gasto.ruta` (no hay tarea automática de limpieza). El mismo hash en una orden se rechaza para evitar registrar dos veces el mismo documento, salvo en la corrección del gasto anulado que ya respaldaba.
- **Integridad.** Las Actions autorizan de nuevo sobre la orden bloqueada y serializan las escrituras mediante su presupuesto antes de comprobar compromiso, capacidad de imputación, gasto y documento. Orden de bloqueo: **operación → presupuesto → contrato M8 → compromiso → gastos confirmados del compromiso → gasto → movimientos/comprobantes**. Tokens con huella y actor protegen creación, edición, confirmación, anulación y adjuntos; las restricciones únicas respaldan esos controles y una violación concurrente responde como reenvío. La migración crea triggers de importes, transiciones, inmutabilidad y no borrado en SQLite y su equivalente (CHECK + triggers `SIGNAL`) en MySQL/MariaDB. Solo la variante SQLite está probada; la contención real y las restricciones en Percona 8.4 están pendientes de prueba aislada.
- **Consultas.** `GastosReales`: totales por orden, compromiso, contrato, partida, periodo y proyecto (`totalesProyecto` agrupa por moneda y nunca convierte; `totalProyecto` falla si hubiera varias), y `resumenOrden` para la conciliación (confirmado neto, borradores y anulados por separado). Evalúan todas las filas; la visibilidad la decide la pantalla.
- **Permisos y auditoría.** Administrador y Supervisor usan `gestionarPresupuesto` dentro de alcance; Auditor usa `verPresupuesto`; Operador no ve importes ni comprobantes sin permiso expreso. La bitácora registra actor, IDs, transición e importe exacto, sin descripción libre ni contenido binario. Eventos: `gasto.creado`, `gasto.borrador_actualizado`, `gasto.comprobante_agregado` (tipo, MIME, tamaño y SHA256; nunca el nombre original ni la ruta), `gasto.confirmado` y `gasto.anulado` (transición de estado). La cancelación M5 se bloquea si hay gastos confirmados; con solo borradores se cancela, y los borradores conservan historia, no acreditan costo y no pueden confirmarse en una orden terminal.
- **Interfaz.** UX-46 ofrece listado filtrado y paginado, borrador, ficha, comprobantes, confirmación, anulación y movimientos. El resumen de presupuesto presenta autorizado, comprometido, disponible y gastado como magnitudes distintas; pagado no disponible. La ficha de la orden (M5/M6/M7) muestra el gasto confirmado y la del proyecto (M8) lo muestra por moneda, separado del avance físico y del valor contractual, solo a quien puede consultar el presupuesto.
- **Evidencia.** `tests/Feature/Presupuestos/GastosM103Test.php` y `GastosIntegridadM103Test.php`; recorrido Playwright aislado (SQLite y disco privado temporales).

Pendiente de ratificación: D-04/D-05 para aprobador económico, evidencia exigible por concepto, tratamiento de correcciones y liberación parcial, conversión de monedas, definición de costo final y cancelación de órdenes con costos incurridos. M10.4 implementa pagos (sección siguiente); M10.5 calcula conciliación y registra solicitudes, sin confirmación de cierre.

### M10.4 — Pagos parciales y totales (RF-083, RF-068, UX-47)

Implementación local pendiente de validación institucional. La migración aditiva `2027_09_15_000001_crear_pagos_m104` crea `pagos`, `comprobantes_pago` y `movimientos_pago`, y añade a `gastos` solo un trigger que impide anular un gasto con pagos registrados. No modifica datos de presupuestos, compromisos, gastos ni contratos. Su reversión se niega si existen pagos, comprobantes o movimientos.

- **Base de la obligación.** El gasto confirmado M10.3 es la única base de pago. Orden, presupuesto, compromiso, contrato y moneda se copian del gasto al crear el borrador y se revalidan al registrar; el formulario solo aporta gasto, importe, fecha efectiva, método, referencia, beneficiario y nota. El valor del contrato no crea una segunda obligación. Un pago no crea gastos, no reduce ni libera compromisos, no modifica contratos y no cierra la orden.
- **Cuatro magnitudes.** Autorizado, comprometido activo, gastado (gastos confirmados) y pagado (pagos registrados) se calculan por separado. Pendiente de pago = gastado − pagado, nunca negativo. Disponible para nuevos compromisos sigue siendo autorizado − comprometido activo. `PagosRealizados` es la única fuente de pagado: cada pago pertenece a un gasto, así que no se cuenta dos veces aunque se consulte por orden, compromiso, contrato o proyecto.
- **Estados.** Borrador (editable con versión; no cuenta) → registrado como efectuado (definitivo e inmutable) | borrador cancelado (con motivo e historial). «Registrado» es una declaración auditada de desembolso hecha por un usuario autorizado; no es una verificación bancaria y no hay conciliación. La reversión de un pago registrado no está habilitada porque falta una política para acreditar devoluciones o anulaciones bancarias (D-05).
- **Registro.** Se revalidan la orden y el presupuesto bloqueados, el gasto confirmado y vigente, la coherencia de moneda, compromiso y contrato, el beneficiario (parte del contrato en pagos contractuales; sin beneficiario externo en pagos no contractuales), la fecha (no futura ni anterior al costo), la evidencia adjunta, la referencia obligatoria en transferencia o cheque, el saldo exacto (pagos registrados + importe ≤ gasto) y la unicidad de la referencia en su contexto. El estado nunca se toma del navegador.
- **Anticipos.** No están habilitados: no hay pago sin gasto confirmado, la fecha no puede preceder al costo y nunca se generan gastos para justificar un pago. Requiere una política formal (D-05).
- **Referencia externa.** Texto acotado (3 a 60 letras, números, espacios y `. / _ -`), escapado en la salida, nunca en URL ni en auditoría (solo `con_referencia`). Quien gestiona la ve completa; quien solo consulta, enmascarada (`••••` y los últimos 4 caracteres). Los duplicados se detectan por contexto mediante `huella_referencia` única: método + moneda + referencia normalizada + beneficiario (o la orden, si no hay beneficiario). No es una unicidad global.
- **Evidencia del desembolso.** Reutiliza la regla de archivo de M10.3, ahora en `App\Support\Presupuestos\ArchivoComprobante`: PDF/JPG/PNG de hasta 10 MB, MIME por `finfo`, extensión canónica, nombre saneado, SHA-256, disco privado, compensación de huérfanos y descarga como adjunto con `nosniff` y `no-store`. Un comprobante de gasto de la orden no se acepta como prueba de pago. Un mismo archivo no respalda dos pagos vigentes de la orden. Los comprobantes se conservan tras la cancelación.
- **Integridad.** Orden de bloqueo: **operación → presupuesto → contrato → gasto → pagos registrados del gasto → pago → movimientos**. Los tokens con huella y actor dan idempotencia al alta, la edición, el registro, la cancelación y los adjuntos; `UNIQUE(pago_id, tipo)` limita cada decisión a un solo efecto. Triggers en SQLite (CHECK + `SIGNAL` en MySQL/MariaDB) protegen: alta solo como borrador, catálogo de estados y métodos, importe positivo, inmutabilidad de registrados y cancelados, saldo en centavos enteros, gasto confirmado al registrar, anulación de gasto con pagos y no borrado. Solo la variante SQLite está probada; Percona 8.4 queda pendiente.
- **Integración.** Con M10.3, anular un gasto con pagos registrados se rechaza; sus borradores se cancelan en la misma transacción. Con M5, la cancelación se bloquea si hay pagos registrados y nunca los revierte. Con M10.2, la reducción por debajo del gasto sigue bloqueada y pagar no libera. M10.5 calcula conciliación y solicita revisión; `FinanzasNoDisponibles` conserva el bloqueo de cierre definitivo.
- **Permisos y auditoría.** Administrador y Supervisor dentro de `gestionarPresupuesto`, sin excepción de reglas. Auditor con `verPresupuesto`: consulta y descarga. Operador sin acceso. No hay rol aprobador nuevo. Eventos: `pago.creado`, `pago.borrador_actualizado`, `pago.comprobante_agregado`, `pago.registrado` y `pago.cancelado`, con IDs, importe exacto, método y transición, nunca la referencia, la observación, el motivo, el nombre original ni la ruta. El evento `pago.revertido` no existe porque la reversión no está habilitada.
- **Interfaz.** UX-47 ofrece el listado con saldos por gasto, filtros y paginación, el formulario en dos pasos (elegir gasto y luego el borrador, con la moneda no editable) y la ficha con evidencia, edición, registro con confirmación explícita, cancelación e historial. Presupuesto, gastos, orden y proyecto muestran pagado y pendiente. El contrato M8 muestra valor, comprometido activo, gasto confirmado, pagado y pendiente, solo con `verPresupuesto`.
- **Evidencia.** `tests/Feature/Presupuestos/PagosM104Test.php` y `PagosIntegridadM104Test.php` (carreras A–H simuladas secuencialmente en SQLite), más el recorrido Playwright aislado.

### M10.5 — Conciliación económica y solicitud de cierre (RF-084, RF-086 parcial, UX-48)

La conciliación reutiliza las fuentes M10.1–M10.4 sin copiar movimientos: estimado = versión vigente, autorizado = última aprobada, comprometido = suma vigente de compromisos activos, disponible = autorizado − comprometido, gastado = gastos confirmados no anulados y pagado = pagos registrados. Pendiente = gastado − pagado; desviación = gastado − autorizado y porcentaje = desviación / autorizado × 100 con dos decimales HALF_UP cuando autorizado > 0. Se calcula por orden, sin JOIN entre comprobantes, gastos y pagos que multiplique importes. La desviación negativa no acredita ahorro.

`ConciliacionEconomica` separa compromisos originales, activos, ya respaldados por gasto y remanentes sin gasto. Una obligación plenamente gastada y pagada conserva su compromiso histórico; pagar no libera fondos. Se comprueban monedas y versiones, comprobantes, pagos pendientes, compromisos propuestos o sin gasto, contratos y el hito técnico. La validez de partidas sigue protegida por M10.1–M10.3; no se calcula un límite por partida sin política aprobada. Los contratos del proyecto se incluyen aunque todavía no tengan compromiso o gasto: borrador, formalizado, terminado o cancelado no prueban por sí solos la extinción de todas las obligaciones. Sin una política D-05, el cierre contractual queda bloqueado. Los importes de distintas monedas no se convierten ni se suman como si fueran comparables.

El hito técnico previo es `en_revision` con recepción conforme vigente y los demás requisitos de `RequisitosOrden::cierreTecnico` cumplidos, excluyendo el requisito financiero para evitar circularidad. La transición final de M5 sigue pasando por `ControlFinancieroOrden`, actualmente `FinanzasNoDisponibles`, que devuelve «No verificable». Una orden histórica sin presupuesto y sin movimientos resulta «No aplica», sin presupuesto ficticio ni aprobación de cierre. Una orden con contrato o movimientos sin presupuesto queda bloqueada.

La migración aditiva `2027_10_01_000001_crear_conciliacion_cierre_m105` crea fotografías inmutables en `conciliaciones_financieras` y solicitudes en `cierres_financieros`. La fotografía conserva importes, moneda, versión aprobada, comprobaciones, actor, fecha y huella SHA256 de los datos evaluados. `GestionCierreFinanciero` recalcula bajo bloqueo de orden y relaciones antes de registrar una solicitud; una huella obsoleta se rechaza y una solicitud pendiente se marca desactualizada al evaluar datos nuevos. Tokens ligados a actor y orden, índices únicos y transacciones controlan reenvíos. La reversión se niega si existe historia. SQLite verifica triggers y restricciones; falta certificar Percona 8.4 con transacciones independientes.

Estados actuales de solicitud: `pendiente_autorizacion`, `desactualizado` y `retirado`. No existe la transición a «cerrado financieramente»: D-04/D-05 aún no define una facultad institucional para decidir. Ni Administrador ni aprobador técnico obtiene esa autoridad por rol. Se puede consultar, evaluar, solicitar y retirar dentro de `verPresupuesto`/`gestionarPresupuesto`; Operador no consulta cifras, Auditor solo lee. La base rechaza un estado «cerrado» forzado. Tampoco se permiten cambios económicos automáticos ni se desbloquea la finalización M5. La inmutabilidad de un cierre confirmado queda como requisito para la futura política y migración que habilite legalmente esa decisión.

UX-48 presenta resumen, fórmulas, comprobaciones, incidencias, fotografías paginadas y solicitudes; los motivos y enlaces respetan el alcance financiero. La auditoría registra evaluación, solicitud, desactualización y retiro con IDs, importes y estados estructurados, sin contenido documental o referencias bancarias. M6, M7 y M8 consultan la misma orden canónica, sin duplicar costo. Siguen pendientes D-04/D-05/D-10: autoridad y separación de funciones, acreditación de extinción contractual, obligaciones de órdenes históricas, documentación requerida, política de correcciones/reapertura y pruebas de concurrencia/triggers en Percona.
