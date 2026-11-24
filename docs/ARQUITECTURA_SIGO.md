# SIGO — Arquitectura consolidada de la reestructuración

**Producto:** Sistema Integral de Gestión de Operaciones, Mantenimiento y Proyectos.
**Rama:** `feature/sigo-redisenio`. **Revisión documental:** 24/11/2026.
**Estado:** once módulos adoptados. F1.1 (procesos/subáreas) y F1.2 (nuevo M3, activos) fueron autorizadas por el usuario; D-01/D-02 confirmadas y D-03 confirmada en lo que define F1.2. Las demás funcionalidades y la aplicación de migraciones sobre datos existentes requieren revisión separada. Las secciones 10 y 11 actualizan los contratos de F1.1 y F1.2; las referencias a preparación documental describen F0.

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

**Finanzas:** persistir moneda e importes exactos, no floats. Separar estimado, aprobado, comprometido pendiente, gasto incurrido, pagado y costo final. Definir si el indicador de compromiso es pendiente o acumulado antes de calcular disponible; no restar el mismo gasto dos veces. Como propuesta de saldo: disponible = aprobado − compromisos pendientes − gasto reconocido, con liberación de compromiso al reconocer gasto. Ratificar en D-05, incluidas anulaciones y anticipos.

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

### Vínculo futuro con recursos reservables (M9), no implementado

`recursos` (preliminar) ya tiene `marca_modelo`, `numero_serie`, `ubicacion` y área propias; duplicarlas en `activos` produciría dos fichas físicas inconsistentes (RF-020). Propuesta para revisar con D-12, sin migración en F1.2:

1. Columna nueva `recursos.activo_id` nullable, FK restrictiva y **única**, permitida solo para recursos `individual`; un recurso por cantidad no representa un equipo único.
2. Al vincular, la ficha física (serie, marca/modelo, ubicación) se lee del activo; los campos del recurso quedarían como históricos o se retirarían tras un backfill revisado por ID. No se generan activos automáticamente desde recursos.
3. Reglas por aprobar antes de implementar: si el estado técnico del activo (averiado, fuera de servicio, inactivo) bloquea nuevas reservas y entregas como hoy lo hace el estado del recurso; si el alcance por área de M9 se sustituye por el alcance por proceso; y cómo convivirá «en mantenimiento» de ambos módulos. Hasta entonces M9 conserva sus reglas sin cambios.
