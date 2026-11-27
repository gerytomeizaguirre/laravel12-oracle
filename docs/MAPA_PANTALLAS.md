# SIGO — Mapa de pantallas reales y cobertura pendiente

**Rama:** `feature/sigo-redisenio`. **Reconciliación:** 24/11/2026.
**Inventario:** 21 pares nuevos `code.html`/`screen.png`, 25 pares anteriores en `old/` y una guía `sigo_enterprise/DESIGN.md`. Se revisaron HTML, scripts de interacción y PNG; las capturas coinciden con las revisadas en el análisis anterior. No se modificaron maquetas ni se probaron como aplicación Laravel.

## 1. Convenciones y alcance de cobertura

- **ST-01–ST-21:** identificadores de archivos reales de esta revisión; no renumeran carpetas.
- **UX-01–UX-52:** conservar los ID del mapa previo. UX-53–UX-62 amplían referencias para permisos, externos, móvil y servicios; no implican rutas independientes.
- **Anterior 01–25:** diseños en `old/`. Los códigos SCR incrustados en Stitch no son equivalentes a UX ni ST.
- **E:** diseño principal existente; no certifica backend ni todos los estados. **P:** diseño parcial. **F:** diseño operativo faltante; un botón o título no lo cubre. **R:** reutilizar diseño y/o interfaz anterior, según estado del código indicado.
- «Existe diseño», «existe código» y «está validado» son afirmaciones diferentes. Requerimientos RF y decisiones D se detallan en [REQUERIMIENTOS_SIGO.md](REQUERIMIENTOS_SIGO.md).

Las rutas de esta sección son locales relativas a `docs/`: las maquetas están ignoradas en Git y los enlaces requieren conservarlas localmente. Cada enlace HTML tiene un PNG hermano.

## 2. Inventario real de las 21 pantallas nuevas

| ID | Nombre / ruta HTML | Módulo nuevo | Referencia UX | Propósito y funciones representadas | Cobertura / corrección |
|---|---|---|---|---|---|
| ST-01 | [Despacho operativo](../stitch_sigo_operations_management_ui/qu_va_a_trabajar_hoy_despacho_operativo/code.html) | NAV | UX-20–22 | Cinco pasos; sin subárea/activo; catálogo o trabajo específico; seis acciones. | Parcial: selección y despacho simulados; faltan errores y acciones por permisos. |
| ST-02 | [Directorio de usuarios](../stitch_sigo_operations_management_ui/m1_directorio_central_de_usuarios_y_accesos_scr_05/code.html) | M1 | UX-04,06 | Listado, filtros, detalle, estado y asignaciones. | Disponible como referencia; 2FA/LDAP y límites económicos no aprobados. |
| ST-03 | [Alta/edición de usuario](../stitch_sigo_operations_management_ui/m1_alta_edici_n_de_usuario_y_asignaci_n_de_cuadrilla_scr_06/code.html) | M1 | UX-05 | Identidad, rol, cuadrilla y procesos. | Parcial: PNG recorta modal; adaptar invitación existente y excluir integraciones no acordadas. |
| ST-04 | [Matriz de permisos](../stitch_sigo_operations_management_ui/m1_matriz_de_roles_y_permisos_granulares_scr_08/code.html) | M1 | UX-53 | Cuatro roles, capacidades y restricciones. | Parcial: rol personalizado contradice roles fijos; aprobación/cierre/eliminación mezclados. |
| ST-05 | [Personal externo y asignaciones](../stitch_sigo_operations_management_ui/m1_m8_flujo_de_asignaci_n_de_personal_contratista_externo/code.html) | M8 + M1/M5 | UX-41,54 | Padrón de personas, empresa, contrato, cuadrilla, OT y vencimientos. | Parcial: no sustituye catálogo de empresas; D-06 limita datos personales y habilitación. |
| ST-06 | [Alta/homologación de externo](../stitch_sigo_operations_management_ui/m1_m8_modal_de_homologaci_n_de_operario_externo_homologar/code.html) | M8 + M1 | UX-55 | Identidad, empresa/contrato, documentos y asignación por período. | Parcial: biometría, salud y acceso físico exceden alcance confirmado. |
| ST-07 | [Procesos y subáreas](../stitch_sigo_operations_management_ui/m2_procesos_y_sub_reas/code.html) | M2 | UX-09–11 | Listado, estado, responsables, proceso sin subáreas y alta de proceso en HTML. | Parcial: completar edición/subáreas, coherencia de opcionalidad e inactivación con trabajo abierto. |
| ST-08 | [Activos y equipos](../stitch_sigo_operations_management_ui/m3_activos_y_equipos/code.html) | M3 | UX-13–15 | Listado, ficha, alta, QR, documentos e historial preventivo/correctivo en HTML. | Parcial: alta exige subárea; faltan tipos configurables y variantes genéricas. |
| ST-09 | [Catálogo de actividades](../stitch_sigo_operations_management_ui/m4_cat_logo_de_actividades_y_planificaci_n_peri_dica/code.html) | M4 | UX-16–18 | Plantillas, criterios, evidencia, frecuencia por tiempo/uso y enlace a M6. | Parcial: no hay editor completo; no confundir horómetro de equipo con propiedad de plantilla. |
| ST-10 | [Órdenes de trabajo](../stitch_sigo_operations_management_ui/m5_rdenes_de_trabajo/code.html) | M5 | UX-23–28 | HTML: tabla, Kanban, detalle, autorización, ejecución y conformidad. | Parcial y discrepante: PNG muestra M3; faltan alta, decisiones y cierres completos. |
| ST-11 | [Calendario de mantenimiento](../stitch_sigo_operations_management_ui/m6_calendario_y_planes_de_mantenimiento/code.html) | M6 | UX-18,19,29–32 | Calendario y panel diario con preventivos/correctivos; abrir OT. | Parcial: pestañas Gantt/correctivos/historial solo cambian estilo; falta editor del plan. |
| ST-12 | [Tickets e incidencias](../stitch_sigo_operations_management_ui/m7_tickets_e_incidencias/code.html) | M7 | UX-33–35 | Bandeja, detalle, evidencias, asignar, pedir información y convertir a OT. | Parcial: falta ciclo de resolución/verificación y derivación a proyecto. |
| ST-13 | [Proyectos y contratos](../stitch_sigo_operations_management_ui/m8_proyectos_y_contratos/code.html) | M8 | UX-36–41 | Tres modalidades, hitos, contrato/garantías y valorizaciones resumidas. | Parcial: pestañas contratos/entregables no tienen contenido propio; faltan formularios y recepción. |
| ST-14 | [Recursos y reservas](../stitch_sigo_operations_management_ui/m9_recursos_y_reservas/code.html) | M9 | UX-42–44 | Disponibilidad, conflictos, alternativas, despacho y kits. | Parcial: completar período/cantidad, cancelación, entrega y devolución; reutilizar anterior 18. |
| ST-15 | [Presupuestos, gastos y pagos](../stitch_sigo_operations_management_ui/m10_presupuestos_y_control_financiero/code.html) | M10 | UX-45–48 | Resumen, partidas, facturas/valorizaciones y estados de pago. | Parcial: faltan registros, aprobaciones y conciliación; corregir gasto frente a pago. |
| ST-16 | [Dashboard gerencial](../stitch_sigo_operations_management_ui/m11_dashboard_gerencial_e_inteligencia_operativa/code.html) | M11 | UX-49,50 | Filtros, indicadores, proyectos, costos, tickets y botones PDF/Excel. | Parcial: el centro de informes está en UX-50 (M11.3, `/reportes`); predicción y automatismos no están acreditados. |
| ST-17 | [Bitácora transversal](../stitch_sigo_operations_management_ui/bit_cora_de_auditor_a_y_trazabilidad_transversal/code.html) | SRV | UX-52 | Filtros, eventos y comparación de cambios. | Parcial: quitar promesas de PKI, certificación e inmutabilidad no implementadas. |
| ST-18 | [Campo: mis OT](../stitch_sigo_operations_management_ui/pwa_campo_mis_ots_del_turno/code.html) | M5 | UX-26,56 | Asignadas del turno, estado, avance, continuar e iniciar. | Parcial: offline/sincronización anunciados; sin resolución de conflictos. |
| ST-19 | [Campo: ejecutar OT](../stitch_sigo_operations_management_ui/pwa_campo_detalle_y_ejecuci_n_de_ot/code.html) | M5 | UX-26,57 | Checklist, medición, tiempo, fotos y pedir visto bueno. | Parcial: no demuestra aprobación, guardado offline ni rechazo de medición. |
| ST-20 | [Campo: QR de activo](../stitch_sigo_operations_management_ui/pwa_campo_esc_ner_qr_de_activo/code.html) | M3 + M5/M6/M7 | UX-15,58 | Buscar TAG, identificar activo, leer ficha e ir a OT/falla/historial. | Parcial: falta cámara denegada, código inválido, sin acceso y sin conectividad. |
| ST-21 | [Campo: reportar falla](../stitch_sigo_operations_management_ui/pwa_campo_reportar_falla_offline/code.html) | M7 | UX-34,59 | Activo, gravedad, síntomas, fotos, audio y reporte. | Parcial: sin variante sin activo ni cola/reintentos; transcripción y push no aprobados. |

No se detectaron duplicados exactos de contenido entre los HTML/PNG revisados. **ST-10 tiene una duplicación visual incorrecta de M3 en su PNG**, aunque su HTML sí contiene órdenes. ST-02/03 y ST-05/06 son listado/detalle/formulario complementarios; ST-18–21 son variantes móviles. El historial M3/M6/móvil debe consultar una fuente común.

## 3. Cobertura de las referencias funcionales UX

La tabla identifica qué existe realmente; F significa ausencia del flujo completo aunque exista un acceso en otra pantalla. Crear/editar/detalle pueden compartir componentes.

| UX | Módulo | Necesidad | Diseño real o anterior | Estado y trabajo pendiente |
|---|---|---|---|---|
| UX-01 | M1 | Inicio de sesión | Anterior 01 | R: autenticación existente; conservar |
| UX-02 | M1 | Recuperación y restablecimiento | Anterior 02 | R: recuperación/restablecimiento existentes |
| UX-03 | M1 | Mi perfil | Anterior 03 | R: perfil existente |
| UX-04 | M1 | Listado de usuarios | ST-02; anterior 05 | E/R: directorio; adaptar alcances nuevos |
| UX-05 | M1 | Alta y edición de usuario | ST-03; anterior 06 | P/R: conservar invitaciones y validación actuales |
| UX-06 | M1 | Detalle de usuario | ST-02; anterior 07 | P/R: detalle lateral; adaptar datos externos |
| UX-07 | M2 | Áreas administrativas | Anterior 08 | R: áreas existentes; no sustituir por procesos |
| UX-08 | M2 | Ficha de área y supervisores | Anterior 09 | R: área y supervisores existentes |
| UX-09 | M2 | Listado de procesos configurables | ST-07 | E: listado de procesos |
| UX-10 | M2 | Crear/editar proceso | ST-07 | P: alta en HTML; completar edición/errores |
| UX-11 | M2 | Subáreas de un proceso | ST-07 | P: listas/opcionalidad; completar administración de subáreas |
| UX-12 | M3 | Catálogo de tipos de activo | Sin diseño específico | F: CRUD de tipos y atributos configurables |
| UX-13 | M3 | Listado de activos individuales | ST-08 | E: inventario filtrable |
| UX-14 | M3 | Registrar/editar activo | ST-08 | P: corregir subárea obligatoria y ficha genérica |
| UX-15 | M3 | Ficha e historial del activo | ST-08,20 | P: historial sí incluido en HTML; integrar lecturas/costos/tickets |
| UX-16 | M4 | Catálogo de actividades predefinidas | ST-09 | E: listado y detalle de plantilla |
| UX-17 | M4 | Crear/editar actividad de catálogo | ST-09, solo botones | F: editor de catálogo y criterios |
| UX-18 | M4 + M6 | Plan preventivo y periodicidades | ST-09,11 | P: reglas resumidas; falta edición de regla y plan |
| UX-19 | M6; consulta M11 | Agenda de mantenimiento programado | ST-11 | M11.2: `/calendario` institucional de solo lectura (mes, semana y agenda). Incluye preventivos reales, fechas «Previsto» calculadas, correctivos, órdenes y demás fechas registradas; filtros autorizados y estado vacío. No tiene Gantt ni edición del plan. |
| UX-20 | NAV | ¿Qué va a trabajar hoy? | ST-01 | E: selección de proceso |
| UX-21 | NAV | Recorrido dinámico de selección | ST-01 | P: filtros simulados; reinicio y cuatro variantes |
| UX-22 | NAV | ¿Qué acción realizará? | ST-01 | P: acciones simuladas; permisos y destinos no construidos |
| UX-23 | M5 | Listado de órdenes de trabajo | ST-10; anterior 10 | E/R: HTML lista/Kanban; PNG incorrecto |
| UX-24 | M5 | Crear/editar orden y planificación | Anterior 11; botón ST-10 | P/R: ampliar formulario con contexto, modalidad y autorización |
| UX-25 | M5 | Detalle de orden de trabajo | ST-10; anterior 12 | P/R: detalle; faltan decisiones y recepción |
| UX-26 | M5 | Ejecución y seguimiento de actividades | ST-18,19; anteriores 13–15 | P/R: reutilizar ejecución existente; móvil pendiente |
| UX-27 | M5 | Autorización técnica y presupuestaria | ST-04,10,15, alusiones | F: bandeja y expediente de aprobación/devolución/reenvío |
| UX-28 | M5 | Recepción, conformidad y cierre | ST-10,13,15, alusiones | F: recepción conforme/no conforme y ambos cierres |
| UX-29 | M6 | Listado de planes de mantenimiento | ST-11, contador/calendario | F: listado administrable de planes |
| UX-30 | M6 | Ficha de plan preventivo | ST-09,11, enlaces | F: ficha/edición/activación de plan |
| UX-31 | M6 | Mantenimientos próximos, atrasados y realizados | ST-11 | P: agenda y día; faltan vencidos y consulta completa |
| UX-32 | M6 | Detalle de intervención e historial técnico | ST-08,11,19 | P: historial y ejecución; completar diagnóstico y recepción |
| UX-33 | M7 | Bandeja de tickets e incidencias | ST-12; anterior 19 | E: bandeja |
| UX-34 | M7 | Registrar ticket/reporte de falla | ST-21; anterior 20 | P: móvil; completar reporte sin activo y escritorio |
| UX-35 | M7 | Detalle y atención de ticket | ST-12; anterior 21 | P: triage; completar resolución y reapertura |
| UX-36 | M8 | Listado y seguimiento de proyectos | ST-13 | E: cartera con tres modalidades |
| UX-37 | M8 | Crear/editar proyecto y alcance | ST-13, botón | F: alta/edición/alcance de proyecto |
| UX-38 | M8 | Cronograma, hitos y entregables | ST-13 | P: hitos; falta presentación/aceptación/rechazo de entregables |
| UX-39 | M8 | Catálogo de empresas contratistas | ST-05,13, referencias | F: empresa contratista como catálogo; padrón de personas no basta |
| UX-40 | M8 | Contratos, garantías y vigencia | ST-13 | P: contrato y garantía resumidos; falta administración |
| UX-41 | M8 | Asignación de ejecución interna/externa/mixta | ST-05,06,13 | P: personal externo; falta distribución por actividad/hito |
| UX-42 | M9 | Catálogo y disponibilidad de recursos | ST-14; anterior 16 | E/R: catálogo; código preliminar requiere revisión |
| UX-43 | M9 | Registrar/editar recurso | Anterior 17 | R: formulario preliminar; nuevo vínculo a activo pendiente |
| UX-44 | M9 | Detalle, reservas y movimientos de recursos | ST-14; anterior 18 | P/R: completar reserva/cancelación/devolución |
| UX-45 | M10 | Presupuestos y partidas por trabajo | ST-15 | P: resumen; falta elaboración/versionado/aprobación |
| UX-46 | M10 | Registro de gastos y comprobantes | ST-15, botón y lista | F: formulario y detalle de gasto/comprobante |
| UX-47 | M10 | Pagos y obligaciones contractuales | ST-13,15, estados | F: registro/aplicación de pago parcial y saldo |
| UX-48 | M10 | Resumen financiero y cierre económico | ST-15 | P: resumen; falta cierre financiero completo |
| UX-49 | M11 | Dashboard gerencial de operaciones | ST-16; anteriores 04,22 | M11.1: panel Blade en `/panel` con conteos reales, filtros autorizados y resumen económico por moneda. M11.4: `/tendencias` para series de hechos fechados, planificación vigente y estados actuales por cohorte, con filtro por área/proceso, agrupación semanal/mensual/trimestral, SVG y tabla accesible; sin predicción ni estados históricos inferidos. |
| UX-50 | M11 | Centro de informes y exportaciones | Anterior 23; botones ST-16 | M11.3: `/reportes` en Blade. Incluye catálogo por rol; filtros validados (criterio de fecha, período, área, proceso, proyecto, estado y tipo); bloque «Consulta aplicada»; tabla de vista previa paginada (25) en una región desplazable; totales del resultado completo y notas de interpretación. Descarga PDF (A4 horizontal, numerado) y XLSX (hojas «Datos» y «Totales»). Muestra estado vacío, errores con `role="alert"` y se puede usar con teclado a 1440 y 390 px. Desde el panel solo hay enlaces, sin filtros transferidos. |
| UX-51 | TR | Centro de notificaciones | Anterior 24; campanas nuevas | M11.2: `/notificaciones` en Blade (historial, sin leer, por tipo, marcar una o varias, abrir con reautorización) y campana con contador en el encabezado. Los recordatorios son calculados; no hay avisos automáticos de vencimiento. |
| UX-52 | TR | Bitácora de auditoría | ST-17; anterior 25 | P: eventos; eliminar promesas criptográficas |
| UX-53 | M1 | Permisos y alcances | ST-04 | P: D-02/D-04; cuatro roles fijos |
| UX-54 | M8 + M1 | Padrón y asignaciones externas | ST-05 | P: D-06; separar personas/empresas/cuentas |
| UX-55 | M8 + M1 | Alta de personal externo | ST-06 | P: D-06/D-10 |
| UX-56 | M5 | Mis OT en móvil | ST-18 | P: online antes de offline |
| UX-57 | M5 | Ejecución de OT en móvil | ST-19 | P: permisos, validación y confirmación |
| UX-58 | M3 | Identificación QR | ST-20 | P: D-09; búsqueda manual alternativa |
| UX-59 | M7 | Reporte de falla móvil | ST-21 | P: sin activo, errores y envío online |
| UX-60 | SRV | Documentos privados y versiones | Sin diseño específico | F: expediente, permisos, versiones y vencimientos |
| UX-61 | SRV | Sincronización y conflictos offline | Solo indicadores ST-18–21 | F: condicional D-09; no compromete offline en F1 |
| UX-62 | SRV / M5 | Tipos de gestión configurables | ST-01, acciones fijas | F: catálogo vinculado a flujos admitidos |

## 4. Reutilización de las pantallas anteriores

| Anteriores en `old/` | Reutilización | Diferencia nueva |
|---|---|---|
| 01–03 | Acceso, recuperación y perfil; interfaces M1 existentes | Mantener; no falta reemplazo nuevo para continuar usando M1 |
| 05–07 | Usuarios, formularios y detalle | Procesos/alcances y relaciones externas sin rehacer autenticación |
| 08–09 | áreas y supervisores | Añadir procesos/subáreas como entidades separadas |
| 10–12 | Operaciones, alta y detalle | Presentación como OT; proceso/activo, autorización y cierre |
| 13–15 | Actividades, tareas, notas y evidencia | Ejecución M5; no convertir estas pantallas en catálogo M4 |
| 16–18 | Recursos, alta, reserva con fechas, liberar y conflictos | M9; preservar implementación preliminar y revisar integración |
| 19–21 | Reporte, seguimiento y resolución de incidencia | M7 con derivación a correctivo/proyecto |
| 04,22,23 | Indicadores y centro de informes | M11 con datos de mantenimiento, proyectos y economía |
| 24–25 | Notificaciones y auditoría | Servicios transversales; diseños no acreditan backend completo |

Componentes aprovechables: layouts Blade, marca, campos, avisos, filtros, paginación, estado/prioridad, avance, tareas, notas y archivos privados. No trasladar afirmaciones de firma digital, telemetría o certificación de los diseños anteriores como capacidades del código.

## 5. Recorrido dinámico y flujos faltantes prioritarios

ST-01 contempla nivel general, proceso sin subárea, trabajo sin activo y selección completa. Sus datos son estáticos; el cambio de selección conserva valores dependientes en algunos casos y el despacho solo muestra un mensaje de éxito. Diseñar: selección vacía, IDs incompatibles, ausencia de permiso, inactivos, cambios de selección y confirmación del contexto real.

Prioridad de diseño para F1: UX-10/11 (procesos/subáreas), UX-12/14 (tipo/activo y subárea opcional), UX-17 (catálogo mínimo) y UX-21/22 (cuatro variantes y acciones disponibles). Para etapas siguientes: UX-27/28 (autorización/recepción/cierres), UX-30 (plan preventivo), UX-37–41 (proyectos/empresa/contrato/entregables) y UX-45–48 (economía). No eliminar esos requisitos porque sus formularios no existan todavía.

## 6. DESIGN.md y correcciones de coherencia

[Guía visual local](../stitch_sigo_operations_management_ui/sigo_enterprise/DESIGN.md): Inter, azul institucional, turquesa, tablas densas, tarjetas, estados, navegación y pasos. Sus tokens iniciales y descripción no coinciden totalmente en colores y radios; normalizar durante una fase visual autorizada. Adaptar responsive sin imponer ancho mínimo de escritorio al móvil; revisar tablas recortadas, contraste, foco y modales largos.

Los HTML cargan Tailwind por CDN, fuentes/imágenes externas y usan datos estáticos. Convertir a componentes Blade/Tailwind/Vite locales sin copiar scripts de ejemplo como reglas de negocio. Estados vacíos, validación asociada a campos, confirmación, teclado y permisos deben diseñarse explícitamente.

Correcciones pendientes (sin modificar las maquetas en esta tarea):

- PNG ST-10, obligatoriedad de subárea ST-08 y limitación a infraestructura/CAPEX en proyecto ST-01/13.
- Roles personalizados ST-04 frente a cuatro roles; topes 15.000/25.000/50.000 sin política común; separar aprobar, cerrar y eliminar.
- Gastos/pagos ST-15; definición de KPI y avance físico/financiero ST-16. OEE no se considera sinónimo de disponibilidad ni indicador aceptado sin fórmula/datos.
- «SIGO ERP v4.2», moneda peruana, UTC-5 Lima, DNI/RUC y requisitos sanitarios no son configuración aprobada para SIGO.
- PKI, biometría, LDAP/SSO, RFID/garitas, RENIEC, aseguradoras, SCADA/IoT, SMS, transcripción y predicción no son requisitos aceptados por aparecer en una maqueta. Offline/QR quedan sujetos a D-09.
- Historial M3 sí existe en HTML; Gantt/correctivos M6 y entregables M8 no deben contarse como pantallas completas por sus pestañas.

## 7. Criterio de aceptación visual futuro

Cada flujo debe vincular RF, UX/ST, rol, alcance y decisión D aplicable; incluir datos coherentes, estado vacío, éxito/error, navegación accesible y variantes móviles. La revisión de diseño se acepta separadamente de la prueba funcional. Ningún servicio externo ni dato de ejemplo se presenta como verificado sin evidencia. Este mapa documenta cobertura; no autoriza editar maquetas ni desarrollar.

## 8. Adaptación implementada F1.1

ST-07 permanece intacta. La aplicación completa UX-09–11 con Blade/Tailwind y componentes existentes, por autorización posterior del usuario:

- `/procesos`: código/nombre, área, número de subáreas, responsable y estado; filtros/búsqueda/paginación y contadores dentro del alcance. Sin métricas ficticias de activos ni exportación futura.
- Alta/edición: área opcional (corrige el obligatorio visual), responsable opcional, código permanente tras alta y errores del servidor asociados a campos.
- Ficha de proceso: subáreas opcionales paginadas, acceso a su administración y enlace al área según la política anterior.
- Alta/edición/detalle de subárea: un nivel, código único por proceso y padre permanente. Estado efectivo explicado si el proceso está inactivo.
- Accesos: administración por cuenta, búsqueda/paginación, concesión y revocación auditadas; sin herencia del área.
- Historial integrado para Administrador y Auditor autorizado; no equivale a la futura bitácora transversal completa.

Se reutilizan layout de cuenta, campos, avisos, confirmación y paginación. No se copian datos, scripts, CDNs ni afirmaciones ISO/ERP de Stitch. Despacho, árbol avanzado y módulos posteriores siguen pendientes.

## 9. Adaptación implementada F1.2 (UX-12–15)

ST-08 permanece intacta y se usa como referencia visual. Grupo de menú «Activos y equipos»:

- `/activos` (UX-13): contadores por estado técnico e inactivos dentro del alcance; búsqueda por código, nombre, serie, marca o modelo; filtros de proceso, subárea dependiente, tipo, estado técnico y administrativo; paginación. Sin «criticidad», «próximo mantenimiento», MTTR, QR ni exportación: no existen esos datos.
- Alta/edición (UX-14): proceso obligatorio, subárea opcional filtrada por proceso, tipo filtrado por aplicabilidad (aviso si no hay tipos habilitados), datos técnicos opcionales, estado técnico y responsable. Corrige el alta de ST-08 que exigía subárea. El servidor revalida todo.
- Ficha (UX-15): estado técnico y administrativo diferenciados, ubicación organizacional, información técnica, descripción/especificaciones, «Expediente técnico» sin datos simulados e historial para Administrador/Auditor autorizado.
- `/tipos-activo` (UX-12, solo Administrador): catálogo con búsqueda/estado/orden, ficha con procesos donde se usa (habilitar/retirar) e historial.

## 10. Adaptación implementada F1.3 (catálogo M4)

La maqueta `m4_cat_logo_de_actividades_y_planificaci_n_peri_dica` permanece intacta y se usa como referencia visual. Grupo de menú «Planificación», visible para los cuatro roles:

- `/catalogo-actividades`: contadores dentro del alcance (activas por tiempo, uso, bajo demanda y con evidencia); búsqueda por código o nombre; filtros de periodicidad, estado y contexto dependiente proceso → subárea → tipo → activo (combinación acumulativa); paginación.
- Alta y edición (solo Administrador): código en el alta; definición; periodicidad con secciones que se muestran según el tipo y combinación obligatoria para tiempo + uso; evidencia; filas de criterios ampliables. Editar avisa que se publicará la versión N+1.
- Ficha: versión vigente, criterios, periodicidad y evidencia; aplicabilidad con retiro/reactivación y formulario por nivel (solo destinos vigentes); lista de versiones con consulta de cada una; historial para Administrador y Auditor.
- Omitidos de la maqueta por no existir datos o motor: «próxima ejecución», lecturas de horómetro, exportación y «Programar en M6».

## 11. Adaptación implementada F1.4 (UX-20–22, navegación)

La maqueta `qu_va_a_trabajar_hoy_despacho_operativo` permanece intacta y se usa como referencia visual. Menú «Inicio → ¿Qué va a trabajar hoy?», primera opción y destino tras acceder:

- Indicador de cinco pasos (`aria-current="step"`, pasos completados enlazables, subárea marcada «sin subáreas» cuando se omite), tarjetas de selección con radios accesibles por teclado, botones Anterior/Continuar con indicador de carga, resumen lateral con enlaces «Cambiar» y reinicio con confirmación.
- Proceso: código, nombre, subáreas activas y activos habilitados. Subárea: opción «Directamente sobre el proceso». Activo: búsqueda por código o nombre, paginación de 12, estado técnico visible y «Continuar sin activo». Actividad: versión, periodicidad, criterios, evidencia y niveles por los que aplica, más «Trabajo sin plantilla» con descripción.
- Acción: consultas autorizadas y seis acciones futuras deshabilitadas «Próximamente».
- Estados vacíos: sin procesos asignados, sin activos, sin coincidencias de búsqueda y sin actividades aplicables.
- Omitidos de la maqueta por no existir datos o motor: contadores de trabajo pendiente, prioridades, alertas, órdenes recientes y botones de creación.
