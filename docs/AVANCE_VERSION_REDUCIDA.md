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

Notas:

- El Auditor consulta todas las infraestructuras, mantenimientos y tickets.
- El reporte anónimo por QR (reportes-qr) se conserva tal como estaba; su unión con los tickets queda para la etapa 9.
- Regresión completa tras la etapa 3: 208/208 archivos.
- Las tablas de los módulos eliminados siguen en la base de datos. Se borrarán en una sola migración destructiva al
  final, junto con áreas, subáreas y procesos, para revisarla y autorizarla una vez.

## Pendiente

1. **Tanda B de eliminación:** órdenes, actividades, autorización, recepción, finanzas por orden, planes M6
   anteriores, catálogo anterior, recursos y reservas. Va con la etapa 7, porque los proyectos usan hoy la orden
   central.
2. **Etapa 4:** materiales (inventario por infraestructura y lote, solicitudes desde la tarea, consumo, devolución,
   defectuosos con bloqueo de lote, transferencias parciales).
3. **Etapa 5:** compras y reclamos (recepción parcial, pago separado por el Supervisor financiero, reclamos completos;
   proveedores y contratistas).
4. **Etapa 6:** finanzas (presupuesto institucional, distribución, estado de cuenta, reasignación parcial, cierre
   anual; el Administrador sin importes).
5. **Etapa 7:** proyectos de infraestructura nueva y dentro de una existente (interno, externo e híbrido).
6. **Etapa 8:** predictivo con Python en el servidor.
7. **Etapa 9:** menú nuevo, dashboard, plan de ejecución, reportes centralizados y guía de uso; migración final
   destructiva (tablas eliminadas, áreas, subáreas, procesos y retiro del respaldo transitorio).
