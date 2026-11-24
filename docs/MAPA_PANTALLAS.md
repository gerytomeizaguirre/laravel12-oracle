# SIGO — Mapa de pantallas para Google Stitch y desarrollo

**Edición:** propuesta de rediseño, 24/11/2026. **52 pantallas de referencia**, no compromiso de producir 52 rutas distintas ni prueba de implementación. Crear/editar/detalle pueden compartir vistas y componentes. **Stitch diseña prototipos; no implementa backend, políticas ni persistencia.**

**Conservar:** maquetas antiguas `01–25` como referencia de identidad y de las pantallas ya implementadas M1–M4; actualizar las relacionadas con operaciones, activos, recursos, métricas y reportes. Los números de este documento son **nuevos ID de diseño**, no los ID originales.

**Regla visual:** shell común azul marino/blanco/turquesa, interfaz en español, encabezado, menú según rol, tablas filtrables, detalle con breadcrumbs, formularios reutilizables, estados vacíos, error/success, accesibilidad de teclado y adaptación móvil.

## Inventario propuesto

| ID nuevo | Módulo | Pantalla | Original reutilizable | Elementos esenciales |
|---|---|---|---|---|
| UX-01 | M1 | Inicio de sesión | 01 | Correo, contraseña, recuperación, error, estado de sesión |
| UX-02 | M1 | Recuperación y restablecimiento | 02 | Solicitud y token en vistas separadas |
| UX-03 | M1 | Mi perfil | 03 | Información de cuenta, contraseña, área y avisos |
| UX-04 | M1 | Listado de usuarios | 05 | Búsqueda, roles, estado, área, acciones autorizadas |
| UX-05 | M1 | Alta y edición de usuario | 06 | Invitación sin contraseña, rol y área |
| UX-06 | M1 | Detalle de usuario | 07 | Rol, estado, asignaciones, auditoría |
| UX-07 | M2 | Áreas administrativas | 08 | Listado y filtros por responsable/estado |
| UX-08 | M2 | Ficha de área y supervisores | 09 | Datos y relaciones existentes con usuarios |
| UX-09 | M2 | Listado de procesos configurables | Nueva | Nuevo proceso, editar, activar/inactivar y búsqueda |
| UX-10 | M2 | Crear/editar proceso | Nueva | Código, nombre, descripción, área responsable y estado |
| UX-11 | M2 | Subáreas de un proceso | Nueva | Agregar o prescindir de subáreas; acciones y validación |
| UX-12 | M3 | Catálogo de tipos de activo | Nueva | Tipo genérico, campos técnicos configurables y estado |
| UX-13 | M3 | Listado de activos individuales | Nueva | Código, tipo, proceso, subárea, estado y búsqueda |
| UX-14 | M3 | Registrar/editar activo | Nueva | Identificación, ubicación y datos técnicos reales |
| UX-15 | M3 | Ficha e historial del activo | Nueva | Mantenimientos, tickets, costos, mediciones, documentos |
| UX-16 | M4 | Catálogo de actividades predefinidas | Nueva | Aplicabilidad, criterio, meta, periodicidad |
| UX-17 | M4 | Crear/editar actividad de catálogo | Nueva | Proceso/subárea/tipo/activo, descripción, frecuencia |
| UX-18 | M4 | Plan preventivo y periodicidades | Nueva | Regla por tiempo o uso, próxima ejecución y activación |
| UX-19 | M4 | Agenda de mantenimiento programado | Nueva | Calendario real mensual/semanal y filtros |
| UX-20 | NAV | ¿Qué va a trabajar hoy? | Nueva | Tarjetas de procesos activos según permisos |
| UX-21 | NAV | Recorrido dinámico de selección | Nueva | Subárea opcional, activo opcional, actividades filtradas |
| UX-22 | NAV | ¿Qué acción realizará? | Nueva | Planificar, reportar, mantener, crear proyecto o consultar historial |
| UX-23 | M5 | Listado de órdenes de trabajo | 10 | Estados, tipo, prioridad, responsables, filtros |
| UX-24 | M5 | Crear/editar orden y planificación | 11 | Meta, fechas, proceso/activo, recursos, modalidad, presupuesto |
| UX-25 | M5 | Detalle de orden de trabajo | 12 | Ciclo, actividades, recursos, incidencias, historial |
| UX-26 | M5 | Ejecución y seguimiento de actividades | 13–15 | Tareas, avance, notas, evidencia privada, reasignación controlada |
| UX-27 | M5 | Autorización técnica y presupuestaria | Nueva | Pendiente, aprobar, rechazar, devolver con motivo |
| UX-28 | M5 | Recepción, conformidad y cierre | Nueva | Conforme/no conforme, cierre técnico y financiero |
| UX-29 | M6 | Listado de planes de mantenimiento | Nueva | Planes activos, activos relacionados, responsable |
| UX-30 | M6 | Ficha de plan preventivo | Nueva | Regla de periodicidad, alcance, presupuesto y checklist |
| UX-31 | M6 | Mantenimientos próximos, atrasados y realizados | Nueva | Agenda y lista, estado/fecha, crear intervención |
| UX-32 | M6 | Detalle de intervención e historial técnico | Nueva | Diagnóstico, fecha, costos, documentos, próxima fecha |
| UX-33 | M7 | Bandeja de tickets e incidencias | 19 | Mis tickets, filtros, gravedad, estado y responsable |
| UX-34 | M7 | Registrar ticket/reporte de falla | 20 | Proceso, activo opcional, problema, prioridad y evidencia |
| UX-35 | M7 | Detalle y atención de ticket | 21 | Derivar a correctivo, seguimiento, resolución y cierre |
| UX-36 | M8 | Listado y seguimiento de proyectos | Nueva | Tipo, modalidad, plazos, avance físico y financiero |
| UX-37 | M8 | Crear/editar proyecto y alcance | Nueva | Objetivo, presupuesto, ejecutores y proceso sin activo |
| UX-38 | M8 | Cronograma, hitos y entregables | Nueva | Responsables, fechas, aceptación y correcciones |
| UX-39 | M8 | Catálogo de empresas contratistas | Nueva | Proveedores, contactos, estado y documentos |
| UX-40 | M8 | Contratos, garantías y vigencia | Nueva | Valor, fechas, entregables vinculados y evidencia |
| UX-41 | M8 | Asignación de ejecución interna/externa/mixta | Nueva | Ejecutor por actividad/hito y trazabilidad de costos |
| UX-42 | M9 | Catálogo y disponibilidad de recursos | 16 | Tipo individual/cantidad, estado, período, capacidad |
| UX-43 | M9 | Registrar/editar recurso | 17 | Área, cantidad, vínculo a activo individual y estado |
| UX-44 | M9 | Detalle, reservas y movimientos de recursos | 18 | Reserva, entregar, liberar, cancelar y conflictos |
| UX-45 | M10 | Presupuestos y partidas por trabajo | Nueva | Estimado/aprobado/comprometido, categorías |
| UX-46 | M10 | Registro de gastos y comprobantes | Nueva | Gastos reales, concepto, fecha, partida, adjuntos |
| UX-47 | M10 | Pagos y obligaciones contractuales | Nueva | Monto pagado y pendiente, pagos parciales sin doble conteo |
| UX-48 | M10 | Resumen financiero y cierre económico | Nueva | Presupuesto vs gasto, desviación, conciliación, responsable |
| UX-49 | M11 | Dashboard gerencial de operaciones | 04, 22 | Metas, atraso, mantenimiento, tickets, costos y proyectos |
| UX-50 | M11 | Centro de informes y exportaciones | 23 | Filtros, previsualización, PDF/XLSX y alcance de seguridad |
| UX-51 | TR | Centro de notificaciones | 24 | Aprobaciones, asignaciones, vencimientos y lecturas |
| UX-52 | TR | Bitácora de auditoría | 25 | Actor, entidad, cambios permitidos, filtros y solo lectura |

## Bloques sugeridos para generar con Stitch

1. **Bloque A (UX-01–11):** identidad, cuentas, áreas organizacionales, procesos, subáreas.
2. **Bloque B (UX-12–22):** tipos de activo, activos físicos, catálogo de actividades, planificación y recorrido «¿Qué va a trabajar hoy?».
3. **Bloque C (UX-23–35):** órdenes, autorizaciones, conformidad, mantenimiento y tickets.
4. **Bloque D (UX-36–48):** proyectos/contratos/contratistas, recursos, presupuestos, gastos y pagos.
5. **Bloque E (UX-49–52):** dashboard, informes PDF/XLSX, notificaciones y bitácora.

La pantalla crítica **UX-20** debe enseñar procesos dinámicos y **UX-21** filtros dependientes; UX-22 es un paso de acción contextual. Si no existen subáreas se omite el selector; si se crea una obra nueva no se exige activo. Hacer maquetas explícitas de estos dos casos.

## Estados y escenarios que debe ilustrar Stitch

- Proceso con subáreas y sin subáreas; activo individual existente y proyecto sin activo.
- Registro inactivo visible en historial y no seleccionable para una nueva orden.
- Plan por calendario vs plan por horas de uso; periodicidad «por definir» no activa.
- Ticket nuevo → correctivo asociado; proyecto interno/externo/mixto; contratista con entregable y pago.
- Presupuesto estimado vs aprobado, gasto real y pagos **separados**.
- Autorización pendiente, aprobada, rechazada/devuelta y trabajo bloqueado.
- Recepción conforme/no conforme, corrección y cierre técnico/financiero.
- Operador viendo solo sus tareas y Auditor en modo solo lectura.
- Datos de demostración ficticios. No inventar certificaciones, métricas verificadas ni entidades reales de empresa.

## Diferencias respecto al mapa original de 25

- Original 08/09 `áreas`: conserva departamento administrativo; **nuevas** pantallas 09–11 agregan proceso/subárea.
- Original 10–12 `operaciones`: ahora se presentan como **órdenes de trabajo** con proceso, activo, autorización y cierre.
- Original 13–15 `actividades ejecutadas`: conservar; nuevas 16–19 son **plantillas y periodicidades**, que no deben confundirse.
- Original 16–18 `recursos`: mantener como **reservables**, no ficha de mantenimiento de activo (nuevas 12–15).
- Original 19–21 `incidencias`: adaptar a **tickets** y enlace al correctivo.
- Original 04,22,23 `indicadores/informes`: incorporar indicadores y costos de mantenimientos/proyectos.
- Original 24,25: servicios transversales de notificaciones y auditoría.

## Criterio de aceptación de cada pantalla

Cada prototipo necesita: objetivo, rol autorizado, estado vacío, datos de prueba consistentes, acción primaria clara, componentes reutilizables, breadcrumb, errores relevantes, relaciones filtradas y una nota visible de qué requisitos RF apoya. Ninguna pantalla debe representar integraciones inexistentes como si funcionaran.
