# Avance de la versión reducida

Rama `feature/sigo-reducido`. Este documento resume lo hecho y lo que falta en la reestructuración descrita en
`docs/SIGO_VERSION_REDUCIDA.md`. Cada etapa es un commit local con regresión completa. No hay push ni despliegue:
se harán cuando el usuario lo autorice, posiblemente en un sitio nuevo y no en sigo-pruebas.

## Hecho

| Commit | Etapa | Contenido |
|---|---|---|
| 4ee16c5 | 0 y 1a | Documento de diseño; migración `2029_01_01_000001` (Supervisor titular, operador con base única, Supervisor financiero, sustituciones y préstamos); `AlcanceInfraestructura` |
| 599b538 | 1b | Pantallas «Organización» y «Préstamos de operadores» |
| b9dd5a6 | 1c | Acceso por infraestructura en infraestructuras, activos y mantenimientos, con respaldo transitorio de la regla anterior por área y proceso |
| 4423efe | 2A | Se elimina «¿Qué vas a trabajar hoy?» (despacho); la agenda se llama «Tareas por ejecutar» |
| 06141f7 | 2A | Se eliminan cuadrillas, ausencias, especialidades y planificador |
| 20e29c2 | 2A | Se eliminan inspecciones, plantillas de inspección y permiso de trabajo |
| b4d10f6 | 2A | Se eliminan plazos SLA y encuesta de satisfacción; la prioridad del correctivo se conserva |
| 07e275e | 3a | Ciclo del mantenimiento: Planificado → Aprobado → En ejecución → En revisión → Cerrado o Cancelado. Revisión de calidad con lista de verificación, tareas reabiertas y siguiente ocurrencia del preventivo |
| 0a06e2b | 3b | Tareas con varios operadores |
| 194ca12, 51dc25a | 3c | Tickets simplificados (Registrado, En evaluación, Con mantenimiento, Resuelto, Descartado). El Supervisor genera el correctivo o descarta con motivo; el cierre del correctivo resuelve el ticket y su cancelación lo devuelve a evaluación. «Reportar falla» en la ficha del activo (destino del QR) y en la infraestructura. Se retira el ciclo anterior del ticket y sus vínculos con órdenes y proyectos |
| cddc534 | 4a | Inventario por infraestructura (material y almacén) y estado del lote (disponible, bloqueado, defectuoso); los lotes no disponibles no salen en consumos ni traslados |
| 0b5b7fe | 4b | Solicitudes de materiales desde la tarea: autorización total o parcial (o rechazo con motivo), entrega como consumo del mantenimiento, registro de lo consumido y devolución del sobrante |
| 97e6ccc | 4c | Material defectuoso: el reporte desde la tarea bloquea todo el lote; lo entregado sin usar se devuelve; el Supervisor libera el lote o confirma el defecto |
| d13b14e | 4d | Transferencias solicitadas por el destino y autorizadas total o parcialmente (o rechazadas) por el origen; verificado con 20 pedidas y 12 autorizadas |
| 7b53bbc | 5a | El pago de la factura lo confirma por separado el Supervisor financiero, que consulta todas las compras |
| 8ed77c8 | 5b | Recepción con defectuosos (no entran al inventario ni al gasto) y reclamos al proveedor: envío, sustitución con lote nuevo, reembolso confirmado por el financiero, rechazo y cierre. Verificado: 100 → 70 conformes, 5 defectuosos, 25 pendientes |
| cfdf4f0 | 5c | «Solicitar compra para esta tarea» desde la sección «Materiales» de la tarea |
| 61a7c8d | 6 | Finanzas por infraestructura: distribución del presupuesto institucional por el Supervisor financiero, estado de cuenta, reasignación propuesta-decidida-ejecutada (también parcial) y cierre anual que devuelve los saldos; el Administrador no ve importes |
| bdb71ba | 7 | Proyectos de infraestructura nueva (Administrador; presupuesto institucional del financiero; al recibirla queda incorporada con su Supervisor) o dentro de una existente (su Supervisor; presupuesto de la infraestructura); interno, externo o híbrido con tareas de personal propio o contratista |
| c701022 | 8 | Riesgo predictivo: regresión lineal en Python sobre las lecturas de cada medidor frente a su umbral; aviso con fecha estimada, error y confianza; el Supervisor programa el mantenimiento predictivo o descarta; comando diario |
| 01f5e9b | 9 | Menú según el diseño (§7), plan de ejecución, estado de cada infraestructura en el panel y guía de uso |
| f580f25 | Aceptación | Escenario «falla de un UPS» de punta a punta (§9); el Supervisor titular gestiona el inventario de su infraestructura |

Notas:

- El Auditor consulta todas las infraestructuras, mantenimientos y tickets.
- El reporte anónimo por QR (reportes-qr) se conserva tal como estaba; su unión con los tickets queda para la etapa 9.
- Regresión completa tras la etapa 9 y el escenario de aceptación: 214/214 archivos.
- En el servidor hace falta Python 3 (solo biblioteca estándar) y programar `php artisan schedule:run` para el comando diario; la ruta del intérprete está en `config/prediccion.php`.
- El presupuesto por área anterior sigue activo en transición (órdenes, compras); el estado de cuenta por infraestructura cuenta los gastos de sus mantenimientos.
- En transición, las compras siguen ligadas al área y al proceso; pasarlas a la infraestructura y limitar la solicitud a operadores queda para la limpieza final. Los contratistas se registran en la etapa 7.
- Las tablas de los módulos eliminados siguen en la base de datos. Se borrarán en una sola migración destructiva al
  final, junto con áreas, subáreas y procesos, para revisarla y autorizarla una vez.

- **Tanda B (commit `a0f1aae`):** se retiraron del código órdenes de trabajo y actividades, autorización y
  recepción, presupuestos por orden, planes y catálogo anteriores, recursos y reservas, el módulo de proyectos
  anterior (orden central, contratos, hitos, entregables), calendario, planificación, tendencias e indicadores
  anteriores, con sus rutas, controladores, acciones, consultas, políticas, vistas y pruebas. Las tareas pertenecen
  solo a un mantenimiento o a un proyecto de infraestructura. El catálogo de reportes queda en mantenimiento,
  tickets, inventario, compras, tiempo y confiabilidad. El QR solo identifica activos. Los seeders de demostración
  usan proyectos de infraestructura. Se conserva el manejo global de interbloqueos (`ErrorConcurrencia`).
  Los **modelos y tablas** de esos módulos siguen existiendo (se usan `Operacion::ZONA` y `Operacion::hoy()` en todo
  el sistema, y hay registros históricos ligados); se retiran con la migración final.
- Regresión completa tras la tanda B: 76/76 archivos de prueba (las pruebas de los módulos retirados se eliminaron;
  se añadió `ReportesVersionReducidaTest`, con PDF y XLSX reales).

- **Migración destructiva final, parte 1 (commit `8509e0e`):** `2029_01_13_000001_retirar_modulos_anteriores` borra
  las 94 tablas de los módulos retirados (la base pasa de 173 a 79 tablas) y las referencias a ellas en las tablas que
  se conservan; el QR solo admite activos y el préstamo de operador puede referir un proyecto de infraestructura. No
  tiene reversión: antes de aplicarla sobre datos reales hace falta un respaldo verificado. En el código, `App\Support\Zona`
  sustituye a `Operacion::ZONA`/`hoy()` y se retiraron los 68 modelos de esos módulos. La cobertura preventiva de un
  activo se calcula solo con sus mantenimientos preventivos vigentes, y un operador registra lecturas o abre un período
  de indisponibilidad si tiene un mantenimiento abierto o una tarea asignada en ese activo.
- Regresión completa tras la parte 1: 75/75 archivos de prueba.

## Pendiente

El detalle, por fases y en orden, está en `docs/PLAN_CIERRE_VERSION_REDUCIDA.md`.

1. **Migración destructiva final, parte 2:** pasar a la infraestructura los módulos que aún usan áreas, subáreas y
   procesos (acceso, usuarios, activos y tipos, proveedores sin homologación, compras, materiales, presupuesto, medición,
   tickets y reportes) y después borrar esas tablas; retirar el respaldo transitorio de acceso por área y proceso.
2. **Pendientes menores:** limitar la solicitud de compra a operadores, unir el reporte anónimo por QR con los tickets,
   renombrar los permisos `recursos.*` y limpiar los permisos de módulos retirados en `Rol`.
3. **Verificación, documentación y publicación:** push y despliegue cuando el usuario lo autorice (posiblemente en un
   sitio nuevo), con respaldo previo.
