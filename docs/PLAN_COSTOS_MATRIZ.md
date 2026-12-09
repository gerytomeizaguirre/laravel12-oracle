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
