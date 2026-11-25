# SIGO — Plan técnico de reestructuración incremental

**Rama:** `feature/sigo-redisenio`. **Revisión:** 24/11/2026.
**Estado:** F1.1 (F1-A Organización), F1.2 (F1-B Activos) y F1.3 (catálogo M4, sección 9) autorizadas por instrucciones posteriores del usuario. Las fases restantes y las migraciones sobre datos existentes requieren revisión separada. Las secciones 1–6 conservan la planificación F0; las secciones 7 y 8 actualizan el alcance efectivo.

Referencias: [arquitectura](ARQUITECTURA_SIGO.md), [108 RF y decisiones D-01–D-12](REQUERIMIENTOS_SIGO.md), [21 diseños reales y cobertura UX](MAPA_PANTALLAS.md).

## 1. Punto de partida y restricciones

- M1–M4 anteriores implementados y validados según el usuario; conservar interfaces, políticas, tareas, evidencias e historiales.
- M5 anterior de recursos/reservas preservado en `ee80efc`, pendiente de revisión como nuevo M9. No descartarlo ni reescribirlo por renumeración.
- Rama actual verificada `feature/sigo-redisenio`; HEAD al iniciar esta preparación `21fb41e`, con árbol limpio. `87c949b` es la referencia histórica de M4 anterior, no el HEAD actual.
- En esta entrega solo se editan AGENTS, README, arquitectura, requerimientos, plan y mapa. No modificar `docs/olds/`, código, maquetas, migraciones, dependencias, pruebas, `.env`, SQLite, infraestructura ni respaldos. No ejecutar Laravel.
- No hacer commits, pushes, merges, stash, worktrees ni cambios de rama automáticamente. Las instrucciones anteriores sobre crear otra rama quedan sustituidas por la rama actual.
- La nueva estructura no equivale al antiguo MVP de cuatro semanas. Estimar por entregas después de resolver decisiones y revisar cobertura visual; no prometer un mes para once módulos.

## 2. Secuencia de entregas por dependencia

| Fase propuesta | Resultado verificable | Dependencias y decisiones |
|---|---|---|
| F0 Documentación (actual) | Seis documentos reconciliados, RF trazables, diseños reales/faltantes y F1 revisable | Directrices del usuario; sin desarrollo |
| F1 Fundamentos y navegación | Procesos/subáreas, tipos/activos, catálogo mínimo y recorrido contextual sin despacho ficticio | M1/M2 anteriores; ratificar mínimos D-01/02/03; frecuencia solo definida, no generada |
| F2 Órdenes y autorizaciones | Adaptar operaciones/actividades, contexto nuevo, presupuesto mínimo, solicitud/aprobación/devolución y recepción | F1; D-04/05 y criterios D-07. No habilitar cierre financiero final antes de F5 |
| F3 Recursos y reservas | Revisar e integrar M5 anterior como M9, manteniendo capacidad, períodos, cancelación y uso | F2 y D-12; pruebas de concurrencia aisladas. Adelantado respecto al plan previo porque M6/M8 dependen de recursos |
| F4 Tickets y mantenimientos | Reporte/triage, correctivo vinculado a OT, plan preventivo idempotente, historial técnico | F1–F3; D-07/08. Conformidad técnica sin fingir cierre financiero |
| F5 Proyectos y economía completa | Interno/externo/mixto, contratos, entregables, gasto, pagos parciales, conciliación y cierre técnico-financiero | F2–F4; D-04/05/06/10 |
| F6 Indicadores e informes | Dashboard con fórmulas, consultas e informes PDF/XLSX reales y autorizados | Datos F3–F5; D-11 |
| F7 Campo ampliado, condicional | QR/offline si se aprueban; sincronización segura y conflictos visibles | Flujos online estables, D-09 y decisiones documentales D-10 |

Auditoría, documentos privados y notificaciones se incorporan con cada evento que los necesita. F6 no es el inicio de la seguridad. Las vistas móviles online pueden acompañar ejecución/tickets antes de F7. Un módulo no disponible se presenta como pendiente; no se elimina un control obligatorio para completar una demostración.

Despliegue y migración sobre datos existentes son actividades separadas; ninguna fila autoriza Oracle Cloud, Dploy ni cambios de infraestructura.

## 3. Primera fase técnica F1: alcance concreto para aprobar

**Objetivo demostrable:** un administrador autorizado configura un proceso nuevo con o sin subáreas, registra tipos y activos opcionales, define una actividad de catálogo mínima y un usuario autorizado recorre las cuatro variantes del contexto. Las opciones salen de datos persistidos, no de listas PHP/JS fijas. El recorrido valida y presenta el resumen; no crea órdenes, presupuestos, intervenciones ni tickets mientras esos destinos no estén adaptados.

El catálogo mínimo M4 es una dependencia explícita: sin él no sería real el paso «Actividad». No se implementa en F1 el planificador periódico ni la ejecución de actividades nuevas por plantilla.

### 3.1 Paquetes ordenados

| Paquete | Entrega futura | Modelo conceptual propuesto | RF y pantallas |
|---|---|---|---|
| F1-A Organización | Listar, crear, editar, activar/inactivar procesos y subáreas con responsables y acceso explícito | `procesos`, `subareas`, `proceso_usuario` como alcance propuesto; preservar `areas` y `area_supervisor` | RF-006–013; UX-09–11, ST-07 |
| F1-B Activos | CRUD de tipos, activos individuales, búsqueda, ficha e inactivación con historia conservada | `tipos_activo`, `proceso_tipo_activo`, `activos`; proceso obligatorio, subárea nullable y coherente | RF-014–018; UX-12–15, ST-08 |
| F1-C Catálogo mínimo | Crear/editar plantilla, criterios, versión y aplicabilidad; frecuencia estructurada sin ejecución automática | `catalogo_actividades`, `versiones_catalogo_actividad`, `aplicaciones_catalogo`; no modificar `actividades` | RF-021–026; UX-16/17, ST-09 |
| F1-D Navegación | Selección persistida/autorizada, reinicio de dependientes, trabajo sin activo, resumen y consulta disponible | Contexto validado sin persistir una OT; acciones futuras deshabilitadas con explicación | RF-030–036; UX-20–22, ST-01 |

Son nombres y estructura de revisión, no archivos de migración creados. D-01/02/03 pueden ajustar campos antes de autorizar implementación. Cada paquete debe pasar su revisión antes de integrar el siguiente.

### 3.2 Contrato de datos mínimo

- **Proceso:** código único, nombre, descripción opcional, activo, responsable y área administrativa responsable según D-01; autor y timestamps. Código estable, no derivado de `count()+1`.
- **Subárea:** proceso obligatorio, código único dentro del proceso, nombre, descripción/estado y responsable según política. Sin tabla ficticia «sin subárea»; usar ausencia de relación.
- **Alcance de proceso:** relación única usuario–proceso con estado/capacidades según D-02. No conceder acceso por conocer un ID ni por coincidir el área. Conservar intacto el mecanismo de áreas anterior.
- **Tipo de activo:** código, nombre, descripción y estado; aplicabilidad a procesos mediante relación única. Ficha mínima genérica; campos industriales especializados y editor extensible se concretan en D-03.
- **Activo:** código/TAG único, nombre, tipo, proceso, subárea opcional, ubicación, descripción, habilitación administrativa y estado técnico. Modelo/serie cuando aplique; no exigir campos de bomba a una instalación o vehículo. FK individuales más validación de consistencia tipo/proceso/subárea. Historia inicial vacía explícita, sin mantenimiento ficticio.
- **Plantilla/versiones:** identidad estable; versión con nombre, descripción, meta, criterio de cumplimiento y regla de frecuencia. Cambiar definición crea versión; no editar versiones ya utilizadas. La futura ejecución conservará referencia y copia de criterios. F1 no necesita alterar instancias antiguas.
- **Aplicabilidad:** registro ligado a versión y proceso, con subárea/tipo/activo opcionales coherentes; unicidad y política de combinación según D-03. El servidor filtra sin duplicar plantillas. No guardar nombres de tablas o condiciones SQL editables por usuario.
- **Frecuencia:** clase calendario/uso/no definida, intervalo positivo y unidad permitida; una regla ambigua permanece sin activar para programación. Guardar ancla/lectura solo cuando corresponda. No convertir mensual en 30 días. D-08 se resuelve antes del planificador F4.
- **Auditoría:** ampliar acciones/entidades permitidas en fase autorizada, con actor desde sesión y campos no sensibles. Las altas/ediciones y su evento deben confirmarse coherentemente; rollback no deja evento de éxito.

### 3.3 Permisos y decisiones previas a F1

La propuesta mínima de D-02 es: Administrador configura catálogos y alcances; Supervisor/Operador/Auditor consultan únicamente procesos expresamente autorizados; Auditor no escribe. La eventual facultad del Supervisor para mantener catálogos o el alcance global del Auditor debe ratificarse, no heredarse de las pantallas. Los permisos existentes de M1–M4 permanecen operativos.

Antes de crear nuevas rutas y migraciones, revisar con usuario/asesor: D-01 (subárea y responsabilidad), D-02 (matriz mínima), D-03 (ficha y aplicabilidad). D-04/05/06/09 no bloquean el diseño independiente de catálogos; sí bloquean sus funcionalidades económicas, externas u offline dependientes. La aprobación del alcance F1 no implica aprobar esos otros puntos.

### 3.4 Interfaz y navegación entregables

- Mantener acceso a las vistas anteriores mientras no se adapten; no cambiar su semántica por etiqueta de módulo.
- Completar diseños faltantes UX-12/17 y parciales UX-10/11/14/21/22 en una fase autorizada. Corregir subárea obligatoria de ST-08 en la implementación futura; no editar Stitch en esta tarea.
- Proceso sin subáreas omite selector o muestra «nivel general»; ausencia de activo deja contexto de proceso/subárea válido. Si se elige un activo con subárea, mostrar y validar su contexto real.
- Cambios superiores limpian selecciones inferiores; datos vacíos y ausencia de permisos generan estados claros. Validación en servidor tanto en consulta como en envío del resumen.
- Ofrecer consulta de ficha/historial disponible como acción de lectura. Preventivo, correctivo, ticket, OT y proyecto muestran dependencia pendiente hasta tener destino construido y permisos definidos; ningún botón imprime un falso «autorizado».
- No modificar todavía el estado ni costos de operaciones existentes desde el asistente. Integración de creación de OT con contexto pertenece a F2.

### 3.5 Pruebas planificadas y aceptación F1

| Verificación futura | Evidencia esperada |
|---|---|
| Configuración real | Nuevo proceso/subárea/tipo/activo/plantilla aparece sin deploy ni editar código |
| Cuatro variantes | Con ambos opcionales, solo subárea, solo activo y ninguno; resumen coherente y sin crear órdenes |
| Integridad | Rechazar subárea de otro proceso, tipo no aplicable, activo ajeno y plantilla incompatible, también por POST directo |
| Roles y cuenta activa | Cuatro roles: acceso permitido/denegado explícito; cuenta inactiva y anónimo rechazados |
| Alcances | Lista, selector, contador y ficha no filtran información de procesos ajenos |
| Versiones | Cambiar plantilla genera versión; instancias antiguas de `actividades` permanecen iguales |
| Inactivación | Histórico permanece visible según permiso; no seleccionar retirados para alta; equipo averiado no equivale a baja administrativa |
| Regresión | M1–M4 conservan login, recuperación, perfil, usuarios, áreas, operaciones, tareas y evidencia privada; M9 preliminar no pierde controles |
| Migración compatible | En BD aislada: cargar esquema/base anterior con fixtures, aplicar ampliaciones y comprobar IDs, relaciones y datos previos; ningún backfill automático |
| UX | Teclado, foco, errores asociados, móvil, vacíos, selección reiniciada y acciones pendientes honestas |

Entorno de pruebas futuro: `C:\php84\php.exe`, SQLite `:memory:`, configuración aislada y sin secretos reales; verificar variables exportadas y caché antes de arrancar Laravel. No ejecutar pruebas que carguen `.env` si sigue prohibido. Pint, build Vite y pruebas de regresión corresponden a la fase funcional autorizada, no a esta entrega documental.

**Salida F1:** demostración con datos ficticios de los catálogos y cuatro recorridos; pruebas afectadas/regresión aprobadas; sin modificaciones involuntarias a los registros anteriores. No declarar implementados M5–M11 ni offline como resultado de F1.

## 4. Migraciones futuras: estrategia compatible

F1 prioriza tablas nuevas y no obliga a completar `operaciones.proceso_id` en datos actuales. F2 propondrá FK nullable nuevas en operaciones y una relación opcional de actividad ejecutada con plantilla/versión. Mantener nombres, IDs, códigos e historiales existentes.

Antes de aplicar cualquier ampliación a SQLite existente: autorización específica, revisión de migración/destino, copia consistente y restauración ensayada en entorno aislado por el responsable, prueba de actualización con datos representativos y reporte de diferencias. Esta tarea no crea ni toca respaldos. La preparación de migraciones en código y su ejecución sobre datos existentes son autorizaciones distintas.

Backfill separado e idempotente: correspondencias revisadas por ID, simulación/reporte de no asignados, sin transformar áreas en procesos ni recursos en activos automáticamente. No introducir un proceso comodín para cumplir NOT NULL. Endurecer restricciones después de verificar cobertura real, con plan para registros históricos sin clasificación.

No modificar migraciones históricas ni ejecutar `fresh`, `refresh`, borrados o rollback destructivo. Reversión preferida: aplicación compatible o corrección hacia delante; no prometer que eliminar tablas nuevas conserva información. Pruebas de reservas/ocurrencias/aprobaciones en el motor objetivo aislado son requisito de sus fases antes de publicación.

## 5. Aceptación integral de las fases posteriores

- Preventivo por calendario y, al habilitar uso, lecturas válidas; doble ejecución del planificador no duplica ocurrencia ni OT.
- Ticket → diagnóstico → correctivo → evidencia → conformidad → resolución; no cerrar ticket al derivarlo.
- Autorización por versión; devolución/reenvío, cambio de costo y usuario sin facultad no eluden bloqueo.
- Proyecto interno sin contratista ficticio; externo/mixto con contrato y ejecutor por hito/actividad.
- Presupuesto 1000, gasto 700, pagos 400+300: costo 700 y saldo 0; anulaciones/anticipos según D-05.
- Reserva concurrente nunca supera capacidad; devolución real y cancelación no borran historia.
- Cierre técnico y financiero separados, ambos exigidos según política; ausencia de módulo no equivale a cumplimiento.
- PDF y XLSX auténticos con filtros/permisos, cifras equivalentes y protección contra fórmulas; inspeccionar artefactos reales.
- Offline solo tras D-09: reintentos, duplicados, conflictos, usuario deshabilitado y datos locales expirados.

## 6. Comprobaciones de esta entrega documental

Comprobar enlaces locales de documentación y maquetas disponibles, unicidad/completitud de RF/UX/ST y coherencia entre módulos, decisiones y fases. Revisar diff limitado a los seis archivos, `git diff --check`, rama y `git status --short`. No ejecutar PHP, Composer, npm, migraciones ni pruebas funcionales para validar cambios de texto.

Una entrega documental limpia habilita su revisión, no el comienzo automático de F1. El siguiente trabajo funcional requiere instrucción explícita del usuario después de revisar esta propuesta.

## 7. Entrega funcional F1.1 — alcance efectivo

La instrucción posterior autoriza exclusivamente procesos, subáreas opcionales, relación área–proceso, responsables, accesos y auditoría. Sustituye la restricción documental de F0 para esta entrega. D-01/D-02 fueron confirmadas por el usuario: área opcional, un nivel de subáreas y consulta por asignación explícita. F1-B/C/D, activos, periodicidad y navegación dinámica no se implementan.

Implementación: migración nueva de tres tablas, modelos/políticas/acciones/Form Requests, vistas Blade con menú, listados/filtros/paginación, activación/inactivación sin borrados y concesión/revocación de accesos. No cambia la semántica de M1–M4 anteriores ni de recursos. Los responsables nuevos son supervisores activos, opcionales, sin permiso implícito; los vínculos inactivos existentes se pueden conservar al corregir la ficha.

Aceptación: pruebas de procesos/subáreas, reversión y conservación en SQLite `:memory:`, suite completa, Pint, Vite sin leer `.env` y `git diff --check`. La validación local del usuario se hace después de revisar y autorizar la migración aditiva; ver README. No se ejecuta aquí ninguna migración local ni se altera ningún respaldo.

Antes de aplicar: confirmar que M1/M2 están instalados, revisar migración y reglas de códigos permanentes/responsabilidad/inactivación, verificar destino SQLite y procedimiento de recuperación del responsable. Aplicar solo el archivo nuevo, sin pendientes de otros módulos. Un rollback que borra datos nuevos no conserva historia; preferir corrección hacia delante. D-03 y permisos posteriores deben resolverse antes de su próxima entrega dependiente.

## 8. Entrega funcional F1.2 — alcance efectivo (F1-B Activos)

Autorizada por instrucción posterior del usuario, sobre F1.1 validada. Implementa el nuevo M3: tipos de activo, aplicabilidad tipo–proceso (`proceso_tipo_activo`, confirmada por el usuario), activos individuales con proceso obligatorio y subárea opcional coherente, estado técnico separado de la habilitación administrativa, listados/filtros dependientes/paginación, ficha preparada para historial futuro y auditoría. No implementa catálogo periódico (F1.3), despacho dinámico (F1.4), mantenimientos, tickets, documentos, lecturas, costos ni la integración con M9 (analizada en arquitectura §11).

Aceptación: `tests/Feature/Activos/` (tipos, activos, permisos, IDs manipulados, inactivos, estados, auditoría/rollback y migración reversible en memoria), suite completa, Pint, Vite sin leer `.env` y `git diff --check`. Antes de aplicar: F1.1 instalada, revisar la migración `2026_11_30_000001` y las decisiones listadas en README; aplicar solo ese archivo, sin `fresh`/`refresh`/rollback sobre datos poblados.

## 9. Entrega funcional F1.3 — alcance efectivo (catálogo M4)

Autorizada por instrucción posterior del usuario, sobre F1.2 aplicada. Implementa el catálogo de plantillas de actividad separado de `actividades`: código permanente, versiones inmutables, criterios de cumplimiento estructurados, evidencia requerida, periodicidad estructurada (bajo demanda, tiempo, uso o combinada con significado explícito) y aplicabilidad por proceso, subárea, tipo de activo o activo, con combinación acumulativa y el contrato `ActividadesAplicables` para F1.4. Las reglas de aplicabilidad se ligan a la identidad de la plantilla, no a cada versión (desviación respecto de la propuesta F0 «ligado a versión», pendiente de validación). No implementa navegación dinámica (F1.4), generación de órdenes u ocurrencias, lecturas de horómetro, planes preventivos (M6) ni el vínculo plantilla → actividad ejecutada (diseñado en arquitectura §12).

Aceptación: `tests/Feature/Catalogo/` (plantillas, versiones, periodicidades válidas e inválidas, criterios, los cuatro niveles, IDs manipulados, inactivos, resolución por contexto, bloqueos cruzados con F1.2, acceso de los cuatro roles, auditoría/rollback y migración reversible en memoria), suite completa, Pint, Vite sin leer `.env` y `git diff --check`. Antes de aplicar: revisar la migración `2026_12_01_000001` y las decisiones listadas en la entrega; aplicar solo ese archivo.

## 10. Entrega funcional F1.4 — alcance efectivo (navegación dinámica)

Autorizada por instrucción posterior del usuario, sobre F1.3 confirmada. Implementa «¿Qué va a trabajar hoy?» (`/despacho`): proceso → subárea opcional → activo opcional → actividad de catálogo o descripción → acción, con estado en sesión revalidado en cada solicitud, reinicio de pasos dependientes, acciones de consulta autorizadas y acciones futuras deshabilitadas. Cambia el destino tras iniciar sesión y la raíz `/` a `/despacho`. **Sin migraciones ni tablas nuevas.** No crea órdenes, mantenimientos, tickets, proyectos, presupuestos ni ejecuciones, ni guarda la descripción libre.

Aceptación: `tests/Feature/Despacho/DespachoTest.php` (variantes A–D, cuatro roles, proceso sin subáreas, trabajo sin activo ni plantilla, plantilla con varias reglas sin duplicar, inactivos y reglas retiradas, averiado seleccionable, reinicios, revalidación tras retirar reglas/inactivar/revocar, aislamiento y peticiones o sesión manipuladas sin fuga de nombres, búsqueda y paginación, menú y destino tras acceder, sin escrituras), suite completa, Pint, Vite sin leer `.env` y `git diff --check`. Contrato en arquitectura §13.

## 11. Entrega funcional M5.3 — planificación y autorización de órdenes (F2)

Autorizada por instrucción posterior del usuario, sobre M5.2. Implementa la verificación de planificación, la solicitud de autorización técnica versionada por huella de alcance y las decisiones: aprobar, devolver con motivo, rechazar con motivo, y corregir y reenviar. Los aprobadores son supervisores designados por área, con separación de funciones. El inicio y la continuación de la ejecución quedan bloqueados en el servidor sin autorización vigente. La ficha muestra estado operativo y estado de autorización por separado, la planificación y el historial de solicitudes. Migración aditiva `2026_12_16_000001` (dos tablas nuevas). Quedan pendientes en D-04/D-05/D-06: autorización presupuestaria, montos y umbrales, excepciones a la obligación de autorizar, modalidad, y recepción y cierres.

Aceptación: `tests/Feature/Ordenes/AutorizacionOrdenesTest.php` y `MigracionAutorizacionesTest.php`, pruebas adaptadas del ciclo de vida, suite completa, Pint, Vite sin leer `.env` y `git diff --check`. Contrato en arquitectura §16.
