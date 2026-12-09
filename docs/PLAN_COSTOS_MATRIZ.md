# Plan v4 · Costos de operación, Contabilidad, matriz de activos críticos y predictivo

Rama `feature/sigo-reducido`, sobre `25f9e16`. Desarrollo local con pruebas en SQLite `:memory:`; sin commit, push ni
despliegue hasta su autorización. La planilla de referencia (`tests/Fixtures/matriz-activos-criticos-ejemplo.xlsx`,
ejemplo académico sin datos institucionales) es la columna vertebral del modelo y del reporte.

## Decisiones del usuario

1. Proceso crítico → infraestructura crítica; activo → activo; actividad → tarea; período tal como está; responsable =
   operador interno o empresa externa. El reporte tiene la misma estructura que la planilla.
2. Los pasos de apoyo llevan un solo período: el de su actividad principal.
3. El Administrador ve todo lo monetario (general y por infraestructura); el Supervisor solo su infraestructura; el
   Operador no ve importes.
4. Tarifa por hora propia de cada usuario; costo interno = horas × tarifa; costo externo = monto de contratación.
5. «Presupuesto» pasa a «Contabilidad». Costos por día, semana y mes en proyectos e infraestructuras.
6. Disparador por tiempo, por uso (distancia, horas u otra medida) o lo que ocurra primero; «Dos veces por semana» =
   lunes y jueves; aires acondicionados mensual; sin período = «Pendiente información».
7. Los Supervisores de las infraestructuras importadas los asigna el usuario. Moneda: Q.
8. Comparación interno vs externo en preventivos con historial; reportes con filtros completos.
9. Los proyectos incluyen materiales: de su infraestructura o, si es nueva, de un inventario que gestione su Supervisor.

## Base de datos (`2029_02_01_000001_costos_operacion_y_matriz`)

Solo agrega columnas o permite nulos: `users.tarifa_hora`, `registros_tiempo.tarifa_hora` (congelada),
`tareas_trabajo.periodo_texto`, `costo_contratacion` y `responsable_id` nulo; `mantenimientos.periodo_texto`,
`dias_semana`, `disparador`, `medidor_id`, `intervalo_uso`, `uso_referencia`, `ejecucion`;
`movimientos_material.proyecto_infraestructura_id`; `solicitudes_material.proyecto_infraestructura_id`,
`infraestructura_origen_id` y `mantenimiento_id` nulo.

## Piezas principales

| Área | Archivos |
|---|---|
| Cálculo único de costos | `app/Queries/Contabilidad/CostosOperacion.php`, `FiltrosCosto.php`, `DetalleCosto.php`, `PanelCostos.php` |
| Alcance de importes | `app/Support/Contabilidad/AlcanceCostos.php`, `Importe.php`, `HojaXlsx.php` |
| Contabilidad | `app/Http/Controllers/Contabilidad/ContabilidadController.php`, `routes/contabilidad.php`, `resources/views/contabilidad/*` |
| Comparación | `app/Queries/Contabilidad/ComparacionEjecucion.php`, `CostoPreventivoCorrectivo.php` |
| Matriz e importador | `app/Support/Mantenimientos/MatrizMantenimiento.php`, `app/Actions/Activos/ImportarMatrizActivos.php`, `ImportacionMatrizController.php` |
| Disparadores y predictivo | `PeriodicidadMantenimiento` (días, pendiente), `DisparadorMantenimiento`, `UsoMedidor`, `PrediccionLecturas`, `GestionAvisosRiesgo::evaluarUso`, `ProcesarEfectosLectura` |
| Reportes | `FiltrosReporte`/`ResolverFiltrosReporte` ampliados; `ReporteGastos`, `ReporteSueldos`, `ReporteComparacion` |

## Reglas de cálculo

- Mano de obra: tramos vigentes y cerrados × tarifa congelada (si falta, la actual, señalada).
- Contratación: monto de tareas de empresa externa (fecha: completada o prevista).
- Materiales: consumos − devoluciones de mantenimientos y proyectos, al costo de cada movimiento.
- Otros costos: gastos del presupuesto registrados en el mantenimiento.
- Compras pagadas: aparte; no se suman al costo de operación (lo comprado se cuenta al consumirse).

## Pendientes y límites

- El programador del servidor (`schedule:run` cada minuto) no está configurado en sigo-pruebas: se instala al desplegar.
- La comparación necesita al menos una ejecución cerrada de cada tipo; sin ella informa «Aún no hay historial».
- El consumo directo («Material usado») sigue siendo de mantenimientos; en proyectos los materiales van por solicitud.
- SQLite no sustituye la validación del motor de producción (MySQL): la migración se revisa con `--pretend` antes de aplicarla.

## Discrepancias observadas

### D-1 · Compra facturada por menos de lo recibido (sigo-pruebas, 09/12/2026)

- Caso: orden de INF-07 Vehículos recibida por **Q 100.00**; el proveedor factura **Q 90.00** (factura 15987, FC-2026-000001).
- `GestionCompras::recibir()` registra el gasto del presupuesto al recibir, al precio de la orden: el estado de cuenta
  muestra «Ejecutado Q 100.00, Disponible Q 99,900.00».
- `GestionFacturasCompra::registrar()` solo exige que lo facturado no supere lo recibido; no ajusta el gasto cuando la
  factura es **menor** (descuento, diferencia de precio, unidad no entregada). Pagar no crea un segundo gasto (correcto).
- Efecto: el presupuesto queda con Q 100 gastados cuando la obligación real es Q 90; quedan **Q 10.00 «por facturar»**
  sin forma de saldarlos (el formulario propone otra factura de Q 10.00) y «Cerrar» la orden solo libera el compromiso,
  no un gasto ya registrado. Contabilidad (compras pagadas) y el estado de cuenta reflejan Q 100.
- Corrección propuesta (pendiente de decisión): al registrar una factura menor que lo recibido, o al cerrar la orden con
  saldo sin facturar, registrar un ajuste (ingreso) por la diferencia en el presupuesto de la infraestructura, para que
  el gasto ejecutado sea lo facturado y la orden quede sin saldo por facturar. Requiere pruebas del estado de cuenta.
- Seguimiento (misma orden, 09/12/2026): la factura de Q 90.00 quedó **Pagada** (PG-2026-000001, por pagar Q 0.00), pero
  el movimiento «Gasto (egreso real)» sigue en **Q 100.00** y el formulario aún propone facturar **Q 10.00**: el egreso
  real queda sobrestimado en Q 10 y la orden nunca aparece saldada.

### D-2 · Quien registra la factura también la paga

- En el mismo caso, Alem Tome registró la factura y registró su pago.
- El comentario de `GestionFacturasCompra` dice que paga «un Supervisor del área distinto de quien registró la factura»,
  pero `FacturaCompraPolicy::pagar` (ajuste del asesor) solo exige supervisar la infraestructura de la compra: la
  segregación de funciones no se aplica. Con un solo Supervisor por infraestructura puede ser intencional; hay que
  decidir si se exige (y quién paga si solo hay uno) o corregir el comentario.

### D-3 · La lista de movimientos sugiere un doble descuento

- «Presupuesto de la infraestructura» lista «Compromiso Q 100.00» y «Gasto (egreso real) Q 100.00» seguidos. El cálculo
  es correcto (el gasto liquida el compromiso y solo se descuenta una vez), pero la lista no lo indica.
- Propuesta: mostrar el compromiso como «liquidado por MP-…» o atenuado, y el saldo comprometido restante.

## Cambios solicitados (implementados el 09/12/2026; ver «Implementación» al final)

### C-1 · Tarea completada sin vuelta atrás y materiales al registrar el avance (09/12/2026)

1. **Completada es definitiva para el operador.** Hoy `GestionTareasTrabajo::avanzar()` permite pasar una tarea de
   «Completada» a «Pendiente» o «En progreso» desde «Registrar avance» (solo «Reabierta» está reservada a la revisión
   de calidad). Cambio: una vez que el operador la registra como completada, no puede volver a cambiar su estado; el
   modal de avance ya no ofrece cambiar el estado. Solo la revisión de calidad del Supervisor (no conforme) la reabre.
2. **Materiales en el mismo modal de avance.** Al registrar el avance, el operador elige ahí mismo los materiales que va
   a utilizar (material del inventario de la infraestructura y cantidad), sin ir a otra sección. Debe seguir la regla
   vigente: la solicitud la aprueba y entrega el Supervisor, y al cerrar se registra lo consumido y lo devuelto.
3. **Abajo, solo el resumen general del mantenimiento.** En la ficha del mantenimiento, la sección de materiales muestra
   únicamente el consolidado de todos los operadores de ese mantenimiento (material, consumido, devuelto, neto y, para
   quien ve importes, el monto), no los formularios por tarea.

### C-2 · Devolver al inventario lo no utilizado al cerrar el mantenimiento (09/12/2026)

- Hoy cerrar un mantenimiento (revisión conforme → Finalizado) no toca las solicitudes de materiales: si el operador no
  registró el uso, la solicitud queda «Entregada» y todo lo entregado cuenta como consumido (sale del inventario y se
  carga al costo del mantenimiento); las solicitudes no entregadas también quedan abiertas.
- Cambio: al cerrar el mantenimiento, automáticamente y en la misma transacción:
  1. Solicitudes «Entregada»: lo entregado que no se registró como consumido vuelve al inventario (devolución a sus
     lotes) y la solicitud queda «Cerrada»; el costo del mantenimiento queda solo con lo realmente usado.
  2. Solicitudes «Solicitada», «Autorizada» o «Autorizada parcial» sin entregar: se cierran sin mover inventario.
  3. Todo queda en el historial del mantenimiento y en la auditoría del material.
- Lo mismo al cerrar un proyecto de infraestructura con solicitudes de materiales.
- Por decidir: si lo «no registrado» se devuelve completo (supuesto: no se usó) o si se exige al operador registrar el
  uso antes de enviar a revisión. Propuesta: exigir el registro al completar la tarea (ver C-1) y devolver al cerrar lo
  que aún quede sin usar.

### C-3 · La ficha del mantenimiento no muestra el presupuesto de la infraestructura (09/12/2026)

- Hoy la ficha del mantenimiento incluye la sección «Costos y presupuesto de la infraestructura» (`mantenimientos/show`,
  `data-costos-mantenimiento`): saldos del presupuesto anual de la infraestructura (asignado, comprometido, ejecutado,
  disponible), la tabla de movimientos presupuestarios y el botón «Registrar costo».
- Cambio: quitar esa sección de la ficha del mantenimiento. El presupuesto de la infraestructura se consulta en
  Contabilidad → Presupuesto. En el mantenimiento queda solo «Costo de este mantenimiento» (mano de obra, contratación,
  materiales y otros costos) y la comparación interno vs externo.
- Mantener la posibilidad de registrar «otros costos» del mantenimiento: mover el botón «Registrar costo» al panel
  «Costo de este mantenimiento» (sigue cargándose al presupuesto de la infraestructura, sin mostrar sus saldos).

### C-4 · Detalle de materiales usados y comprados en «Costo de este mantenimiento» (09/12/2026)

- Hoy el panel muestra una sola línea «Materiales · N material(es)» con el total (`DetalleCosto::de`).
- Cambio: desglosar en el mismo panel:
  1. **Materiales usados**: por material, código y nombre, cantidad consumida, devuelta y neta, costo unitario y monto
     (los movimientos de consumo y devolución del mantenimiento, al costo de cada movimiento).
  2. **Materiales comprados para el mantenimiento**: las compras originadas en él (`origenes_solicitud_compra` →
     solicitud → orden de compra): código de la orden, proveedor, materiales, cantidades, monto recibido y su estado
     (recibida, facturada, pagada). Se muestran como referencia y no se suman de nuevo al total: lo comprado entra al
     inventario y se cuenta al consumirse.
- Mismo alcance de importes: Administrador y Supervisor de la infraestructura; el Operador no ve montos.

### C-5 · Matriz de activos críticos: filtro en pantalla y exportación a PDF (09/12/2026)

- Verificado en sigo-pruebas (09/12): el servidor sí filtra la vista en pantalla (sin filtro 345 filas; INF-02 → 24;
  tipo «Aires Acondicionados» → 8). Lo que confunde en la interfaz:
  1. Los filtros solo se aplican al pulsar «Ver»; cambiar un selector no actualiza la tabla.
  2. «Descargar Excel» es un enlace armado con los filtros ya aplicados: si se cambian los selectores y se descarga sin
     pulsar «Ver», el archivo no coincide con lo elegido en pantalla.
  3. El selector «Activo» lista todos los activos aunque se elija una infraestructura (combinarlos mal da 403), y
     «Responsable» / «Empresa» devuelven la matriz vacía mientras las tareas importadas no tengan asignados.
- Cambio: aplicar el filtro al cambiar cada selector (o un solo botón que filtre), que «Descargar Excel» y «Descargar
  PDF» envíen el mismo formulario (siempre lo que se ve en pantalla), lista de activos dependiente de la infraestructura
  y un aviso cuando no haya responsables o empresas asignados.
- Nuevo: exportar la matriz a **PDF** (horizontal, misma estructura: procesos, activos, actividad, período, responsable,
  12 meses × 4 semanas con P/✓ y, para quien ve importes, el costo), con los mismos filtros y alcance que la pantalla.

### C-6 · Total de costo al final de cada infraestructura en la matriz (09/12/2026)

- En la matriz de activos críticos (pantalla, XLSX y el PDF de C-5), al terminar el bloque de cada proceso crítico
  (infraestructura) agregar una fila «Total INF-xx · nombre» con la suma de la columna COSTO (Q) de sus actividades
  (mano de obra, contratación, materiales y otros del año y los filtros aplicados), y al final un «Total general».
- Solo para quien ve importes (Administrador y Supervisor de la infraestructura); el Operador sigue sin columna de costo.
- En el XLSX la fila total va en negrita, con importe numérico (sin fórmulas) y combinada sobre las columnas de semanas.

### C-7 · Sueldo del período, tiempo aplicado, tiempo no asignado y utilización (09/12/2026)

- Se mantiene el dato que se ingresa: **tarifa por hora** de cada usuario (como ahora). A partir de ella se muestra el
  **sueldo mensual** equivalente = tarifa × horas de la jornada del mes (por defecto 8 h × días laborales).
- El costo de cada tarea, mantenimiento y proyecto no cambia: horas aplicadas × tarifa (no se carga el sueldo completo
  a una tarea).
- Nuevos conceptos por persona y período:
  | Concepto | Cálculo |
  |---|---|
  | Sueldo del período (jornada completa) | 8 h × días laborales del período × tarifa |
  | Tiempo aplicado a mantenimientos y proyectos | horas registradas (cronómetro o declaradas) × tarifa congelada |
  | Tiempo no asignado | sueldo del período − tiempo aplicado (horas y Q) |
  | Utilización | horas aplicadas ÷ horas de la jornada del período (%) |
- Dónde: **Contabilidad → Sueldos** (columnas nuevas y totales) y en la **ficha de cada usuario** (Usuarios → ver):
  sueldo mensual equivalente y, del mes en curso y del anterior, sueldo del período, tiempo aplicado, no asignado y
  utilización. Solo Administrador (y Supervisor para el personal de sus infraestructuras); el Operador no ve importes.
- Configuración: jornada diaria (8 h) y días laborales (lunes a viernes) en config; feriados y permisos quedan para
  una etapa posterior.
- Uso en la comparación interno vs externo: nota de que el costo real del personal interno incluye su tiempo pagado
  sin tareas.

### C-8 · Horas extra (09/12/2026)

- **Cómo se mide el tiempo trabajado:** no por el tiempo conectado al sistema (una sesión abierta no es trabajo), sino
  por los tramos de tiempo que ya existen: cronómetro de «Mi jornada» por tarea o mantenimiento y horas declaradas al
  registrar el avance. Las horas del día de una persona = suma de todos sus tramos de ese día, en todas sus tareas.
- **Varias tareas el mismo día:** se suman; las primeras 8 h son ordinarias y lo que pasa de 8 h es extra. La parte extra
  se asigna a las tareas en orden cronológico (los tramos del cronómetro tienen inicio y fin; las horas declaradas se
  ubican al momento de registrarse). Ej.: tarea A 6 h (08:00–14:00) y tarea B 4 h (14:00–18:00) → B tiene 2 h normales y
  2 h extra; el costo de B lleva el recargo.
- **Recargo:** 1.5 × tarifa por hora (configurable).
- **Máximo por día: 2 h extra.** Lo que exceda 10 h en el día queda registrado en la tarea, pero no se paga como extra:
  se marca «Excede el máximo diario» y no suma al costo de horas extra.
- **Autorización:** las horas extra detectadas quedan «Por autorizar». Las de un **operador** las aprueba o rechaza el
  **Supervisor** de la infraestructura; las de un **Supervisor**, el **Administrador**. Nadie aprueba las propias.
  Rechazadas = horas normales sin recargo; solo las aprobadas cuentan como costo de horas extra.
- **Dónde se ve:** en el costo de cada tarea y mantenimiento (normales + extra con recargo), en Contabilidad → Sueldos
  (horas extra, costo extra, total pagado) y en la ficha del usuario; bandeja «Horas extra por autorizar» para quien
  aprueba; reporte «Horas extra» (PDF y XLSX) por persona, infraestructura y período.
- **Opcional (decidir):** registrar entrada y salida diarias en «Mi jornada» para comparar presencia con tiempo
  aplicado; recargos distintos en días de descanso y feriados (confirmar con Recursos Humanos).

## Implementación de D-1 a D-3, C-1 a C-8 y corrección de «Reasignar» (09/12/2026)

- **Reasignar:** la lista de responsables de la ficha del mantenimiento ofrece operadores de la infraestructura, no supervisores.
- **D-1:** al registrar una factura se puede marcar «Es la factura final». Si es menor que lo pendiente, se crea un gasto
  negativo («Ajuste por factura final», ligado a la orden) por la diferencia: lo ejecutado queda igual a lo facturado y la
  orden no conserva saldo por facturar (el formulario desaparece). Auditoría `compra.ajuste_factura_final`.
- **D-2:** se conserva el ajuste del asesor (paga el Supervisor de la infraestructura, aunque haya registrado la factura); se
  corrigió el comentario de `GestionFacturasCompra`.
- **D-3:** en la orden, el compromiso liquidado por un gasto o liberación aparece atenuado con «Liquidado por MP-…».
- **C-1:** una tarea completada no cambia de estado desde el avance (solo comentarios y evidencias; la revisión no conforme
  del Supervisor la reabre). El modal «Registrar avance» pide materiales y registra el uso de lo entregado; la ficha del
  mantenimiento solo muestra el consolidado de materiales.
- **C-2 (opción b):** al completar, el uso de cada material entregado es obligatorio y lo no usado vuelve al inventario. Al
  cerrar el mantenimiento (revisión conforme) o el proyecto, lo entregado pendiente se devuelve y las solicitudes sin entregar
  se rechazan con motivo.
- **C-3/C-4:** la ficha ya no muestra el presupuesto de la infraestructura; «Costo de este mantenimiento» detalla materiales
  usados (consumido, devuelto, neto, costo) y comprados (orden, proveedor, recibido, facturado, pagado).
- **C-5/C-6:** la matriz filtra en pantalla (infraestructura → activos), las exportaciones usan los mismos filtros, hay PDF
  (A3 horizontal) y total por infraestructura y general.
- **C-7:** `config/jornada.php` (8 h, lunes a viernes). Contabilidad → Sueldos y la ficha de cada usuario muestran el sueldo del
  período, el tiempo aplicado, el no asignado, la utilización, las horas extra y el total pagado; el XLSX tiene las mismas columnas.
- **C-8:** tabla `horas_extra` (`2029_02_02_000001_horas_extra`). Se recalcula al cerrar, declarar o anular un tramo: lo que
  pasa de 8 h en el día es extra hasta 2 h; el exceso queda marcado y no se paga como extra. El Supervisor de la
  infraestructura aprueba las de un operador, el Administrador las de un Supervisor, nadie las propias, y el rechazo exige
  motivo. Solo las aprobadas se cuestan a 1.5×, asignadas en orden cronológico a los últimos tramos del día. Bandeja
  Contabilidad → Horas extra con filtros e informe XLSX/PDF.
- **Límites:** feriados y permisos no descuentan días laborales; las horas extra se calculan por día civil de inicio del tramo
  (un tramo que cruza medianoche cuenta en el día en que empezó).
