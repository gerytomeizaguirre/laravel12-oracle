# SIGO — Arquitectura funcional y técnica actualizada

**Edición:** 2.0 de la especificación (NO significa que SIGO 2.0 esté desplegado)  
**Fecha:** 24 de noviembre de 2026  
**Estado:** propuesta de reestructuración para revisión del asesor; no autoriza migraciones ni despliegues.  
**Producto:** Sistema Integral de Gestión de Operaciones, Mantenimiento y Proyectos.  
**Documento complementario:** [REQUERIMIENTOS_SIGO.md](REQUERIMIENTOS_SIGO.md), [MAPA_PANTALLAS.md](MAPA_PANTALLAS.md), [PLAN_DESARROLLO.md](PLAN_DESARROLLO.md).

## 1. Propósito, fuentes y límites de certeza

SIGO administra el ciclo **configurar → seleccionar → planificar → presupuestar → autorizar → ejecutar → verificar → cerrar → analizar** para una empresa con instalaciones, procesos, equipos y proyectos. Sus catálogos se administran en la aplicación; los valores del Excel son **datos genéricos de referencia, nunca listas fijas en PHP**. Las subáreas son opcionales; las órdenes y proyectos pueden vincularse directamente a un proceso o subárea sin activo.

**Fuentes del alcance:** `Caso_Practico_Gestion_Operativa_Dinamica.docx` (caso y requerimiento complementario), `Catalogo_Generico_ERP_Gestion_Operativa.xlsx`, `Catalogo_ERP_Dinamico_Referencia.xlsx`, `Matriz_Activos_Criticos_Limpia_Ejemplo.xlsx`, `Flujo_Completo_ERP_Gestion_Operativa.pdf`, arquitectura anterior de 8 módulos y 25 maquetas Stitch. Los documentos de referencia describen una necesidad general: decisiones como granularidad de aprobación, porcentajes de cumplimiento, política de costos y reglas de programación siguen sujetas al asesor.

**Datos de ejemplo verificados en los catálogos:** 8 procesos críticos, 43 activos **genéricos** y 345 actividades de referencia. Las hojas no constituyen inventario físico real, no definen subáreas y contienen periodicidades por aclarar. La matriz de mantenimiento muestra una planificación ilustrativa con columnas semanales y sin ejecuciones reales.

**Estado del software y seguridad de cambios:** M1–M4 de la arquitectura anterior están desarrollados, probados localmente en SQLite y guardados en `feature/sigo` (último commit estable informado `87c949b`). El M5 anterior de recursos/reservas está desarrollado inicialmente pero contiene cambios sin commit y ajustes pendientes; no está validado ni desplegado. La rama `main` y Oracle Cloud no deben alterarse por este rediseño. Los 11 módulos definidos aquí **no** equivalen a 11 módulos ya implementados.

## 2. Arquitectura objetivo: 11 módulos y servicios compartidos

| Nuevo módulo | Nombre | Responsabilidad delimitada | Reutilización |
|---|---|---|---|
| M1 | Usuarios, roles y permisos | Acceso, cuentas, cuatro roles, políticas, invitaciones, alcances y auditoría de seguridad. | M1 anterior: mayormente conservar. |
| M2 | Organización, procesos y subáreas | Distinguir áreas administrativas de procesos técnicos; CRUD configurable, subáreas opcionales, responsables, estado y alcance. | M2 anterior + entidades nuevas. |
| M3 | Activos e instalaciones | Catálogo de tipos de activo y equipos individuales, ficha, ubicación, lecturas y referencia al historial. | Nuevo; enlazar con recursos cuando proceda. |
| M4 | Catálogo de actividades y programación | Plantillas de actividades, aplicación a proceso/subárea/tipo/activo, criterios, metas, frecuencias y agenda. | Nuevas tablas; reutilizar actividades ejecutadas de M4 anterior. |
| M5 | Órdenes de trabajo y ejecución | Registro central del trabajo, planificación, autorización, actividades ejecutadas, recursos, conformidad y cierre. | M3–M4 anteriores adaptados, no sustituidos. |
| M6 | Mantenimiento | Planes preventivos, intervenciones correctivas, historial por activo y próximas ejecuciones. | Nuevo; usa órdenes M5. |
| M7 | Tickets e incidencias | Solicitudes, fallas, prioridad, clasificación, seguimiento y derivación a correctivo/proyecto. | Diseñar a partir de antiguo M6 (no implementado). |
| M8 | Proyectos, contratos y ejecutores | Obras, modalidad interna/externa/mixta, contratos, hitos, entregables, recepción y garantías. | Nuevo. |
| M9 | Recursos y reservas | Inventario operativo reservable, capacidad, solapamientos, entrega, liberación y trazabilidad. | Recuperar antiguo M5 cuando se revisen cambios. |
| M10 | Presupuestos, gastos y pagos | Partidas, presupuestos, compromisos, gastos, pagos, costos y desviaciones por trabajo. | Nuevo; control operativo, no contabilidad completa. |
| M11 | Dashboard, agenda e informes | Indicadores, alertas, filtros, calendario, historiales, PDF/XLSX y consultas gerenciales. | Antiguos M7–M8 planificados, reorganizados. |

**Transversales:** notificaciones internas, bitácora de auditoría, gestión privada de archivos, motor de autorizaciones, manejo de estados, programación de eventos y catálogo de tipos de gestión. No requieren ser módulos independientes.

### 2.1 Sistema de navegación dinámico

Después de iniciar sesión aparece **«¿Qué va a trabajar hoy?»** con la secuencia:

**Proceso activo → Subárea activa (si la hay o el usuario la elige) → Activo individual opcional → Plantilla de actividad o descripción libre → Acción / tipo de gestión**.

1. Consultas de opciones desde BD, filtradas por permiso y estado; no catálogos hardcoded ni valores ejemplares obligatorios.
2. Subárea opcional; si se omite, la actividad/trabajo se vincula al proceso. Un proyecto sin activo debe ser válido.
3. Los activos se filtran por proceso y, cuando corresponde, subárea. Solo se muestran plantillas aplicables al contexto (proceso, subárea, tipo de activo o activo individual) con prioridad de especificidad documentada y sin duplicados.
4. La acción depende de los tipos de gestión habilitados y los permisos del actor; acciones iniciales: mantenimiento preventivo, correctivo, ticket, proyecto, otra orden autorizada y consultar historial.
5. Cambiar un selector reinicia la selección dependiente; validar todo en el servidor, no solo en JavaScript.
6. Inactivar un catálogo lo excluye de nuevas órdenes, sin eliminar sus referencias históricas. Un proceso creado en administración se vuelve disponible sin despliegue de código.
7. Tipos de gestión nuevos pueden configurarse **solo si** se enlazan a flujos admitidos por el motor. Un tipo totalmente nuevo con formularios/reglas inéditas puede requerir desarrollo.

## 3. Modelo de dominio y límites semánticos

**Área administrativa (`areas`)** = dependencia que agrupa usuarios y supervisión; **proceso (`procesos`)** = clasificación operativa, independiente del organigrama. Un proceso puede pertenecer a un área administrativa responsable (opcional según política), sin asumir equivalencia 1:1.

**Tipo de activo (`tipos_activo`)** = clase genérica del catálogo, como «Transformadores»; **activo (`activos`)** = equipo/instalación individual con identificador, ubicación e historia, asociado a un proceso y opcionalmente una subárea. Puede existir un proceso sin activos.

**Plantilla (`catalogo_actividades`)** = definición reutilizable con periodicidad y criterio de cumplimiento; **actividad ejecutada (`actividades`)** = instancia perteneciente a una orden (`operaciones`), con responsable, tareas, notas, evidencia y avance. La plantilla puede copiar valores al crear la instancia, guardando relación a la plantilla y la versión/aplicación utilizada, sin alterar la historia cuando se edita la plantilla.

**Orden de trabajo (`operaciones`)** = registro central ya existente que se presenta funcionalmente como Orden/Trabajo/Gestión; puede tener tipo, proceso, subárea y activo opcional, planificación, responsable y estado. **Detalle especializado**: mantenimiento, ticket y proyecto son entidades asociadas, no tres tablas independientes que repliquen campos y costos de la orden.

**Activo vs. recurso:** un activo necesita historial técnico; un recurso reserva capacidad. Algunos equipos son ambas cosas: `recursos.activo_id` opcional con unicidad/validación cuando sea individual. Evitar duplicar fichas técnicas, inventarios y costos.

**Aprobación vs. ejecución:** estado de autorización independiente del estado de operación; evita que una operación planificada aparezca como autorizada por tener un estado determinado. La aprobación precede la ejecución cuando la política lo exija.

**Gasto vs. pago:** un gasto documenta costo/obligación incurrida; un pago registra su liquidación, parcial o total; no sumar gastos y pagos como si fueran costos distintos. Compromisos contractuales no equivalen a gastos ejecutados.

### 3.1 Relaciones y cardinalidades propuestas

| Entidades | Cardinalidad / regla |
|---|---|
| `areas` — `users`, `area_supervisor` | Conservar estructura actual y autorizaciones. |
| `areas` — `procesos` | Área administrativa responsable opcional; proceso es entidad separada. |
| `procesos` — `subareas` | 1:N opcional, subárea siempre pertenece a un proceso. |
| `procesos` — `tipos_activo` | 1:N o N:M para clasificación genérica; decidir según reutilización real (propuesta: N:M `proceso_tipo_activo`). |
| `procesos/subareas` — `activos` | Cada activo tiene proceso obligatorio y subárea opcional del mismo proceso; identificador interno único. |
| `catalogo_actividades` — objetivos | Aplicabilidad por proceso, subárea, tipo de activo o activo individual mediante tabla explícita de relaciones, no SQL polimórfico sin validación. |
| `planes_mantenimiento` — `activos/catalogo_actividades` | 1 plan vincula activo/alcance y plantilla, con regla de frecuencia; genera instancias programadas. |
| `operaciones` — proceso/subárea/activo/tipo_gestion | Proceso obligatorio; subárea/activo opcionales pero coherentes. Relaciones a tipo y autor. |
| `operaciones` — `actividades` — `tareas` | Mantener el modelo probado; opcional `actividades.catalogo_actividad_id`. |
| `tickets` — `operaciones` | Ticket puede originar una orden correctiva o proyecto; conservar ID del ticket origen; no exigir orden durante el reporte inicial. |
| `mantenimientos` — `operaciones` — `activos` | Cada intervención es una ejecución identificada y consultable en el historial del activo. |
| `proyectos` — `operaciones`, `hitos`, `entregables` | Información especializada del proyecto; los entregables se validan por responsables. |
| `proveedores`, `contratos`, `contrato_partes` | Proveedores externos y contratos asociados a proyectos/órdenes; garantía, vigencia y documentos. |
| `asignaciones_ejecutor` | Relación actividad/hito ↔ usuario interno o proveedor/contrato; modalidad interna/externa/mixta en el nivel del trabajo y ejecución. |
| `recursos` — `reservas` | Conservar reservas transaccionales del M5 anterior; posible relación a `activos`. |
| `presupuestos` — `partidas_presupuesto` — `operaciones` | Presupuesto versionado y aprobado; partidas por trabajo/proyecto/mantenimiento. |
| `gastos` — `pagos` — `documentos` | Gasto pertenece a trabajo y opcional partida/contrato; pagos parciales vinculados a gasto/obligación; sin doble conteo. |
| `aprobaciones`, `recepciones`, `cierres` | Evidencia decisiones por actor, fecha, resultado y comentarios; preservar historial. |
| `mediciones_activo` | Lecturas fechadas de horas/odómetro/temperatura/etc. por activo con unidad y origen para análisis histórico. |

```mermaid
flowchart TD
  A[Áreas administrativas / M1-M2] --> P[Procesos dinámicos / M2]
  P --> S[Subáreas opcionales]
  P --> T[Tipos de activos / M3]
  S --> E[Activos individuales / M3]
  T --> E
  P --> C[Catálogo de actividades y frecuencias / M4]
  E --> C
  P --> W[Órdenes de trabajo / M5]
  C --> W
  W --> D[Actividades ejecutadas y tareas]
  W --> O[Aprobaciones]
  W --> M[Mantenimientos / M6]
  W --> K[Proyectos / M8]
  I[Tickets / M7] --> W
  M --> E
  K --> H[Contratos, hitos, entregables]
  W --> R[Recursos y reservas / M9]
  W --> F[Presupuestos, gastos y pagos / M10]
  W --> Q[Recepción técnica y financiera]
  R --> Q
  F --> Q
  Q --> BI[Indicadores e informes / M11]
```

Este esquema es conceptual; el detalle SQL definitivo se obtiene mediante nuevas migraciones y tests de integridad.

## 4. Ciclos funcionales y reglas transversales

### 4.1 Trabajo genérico, autorización y cierre

1. **Planificación:** definir necesidad, proceso/activo opcional, objetivo, meta, período, modalidad de ejecución, responsables, tareas, recursos y costo previsto.
2. **Solicitud de autorización:** según regla del tipo de gestión/monto; aprobar, rechazar o devolver para subsanar; autorización técnica y presupuestaria separables. Rechazo no elimina la orden.
3. **Ejecución:** impedir inicio si falta autorización obligatoria; registrar tareas, avances, evidencias, asignaciones y gastos.
4. **Supervisión:** validar entregables, conformidad o devolver para corrección/reprogramación con motivo.
5. **Cierre:** cierre técnico (actividades/evidencias/recepción/fallas) y financiero (presupuesto, gastos, pagos según política); cerrar solo cuando ambos sean conformes y hayan sido autorizados los cambios necesarios.
6. **Historial y BI:** conservar trazabilidad de actor, fechas, costos y resultados. Las órdenes canceladas conservan toda su historia.

**Estados operativos conservados:** borrador → planificada → en ejecución → en revisión → finalizada; cancelada desde estados permitidos. El **estado de autorización** se modela aparte: no requerida, pendiente, aprobada, rechazada, devuelta para corrección (propuesta a ratificar). Si se modifica alcance/costo tras aprobación, evaluar invalidar/reautorizar según política. No abrir artificialmente estados terminales.

### 4.2 Preventivo

`plan_mantenimiento` + regla de recurrencia → instancias de agenda → orden (sin duplicar el mismo plan/período) → aprobación si procede → ejecución/evidencia/costos → inspección → historial por activo y próxima fecha.

- Frecuencias: intervalo por fecha/día, semana, mes, año, y por medición (horas de servicio, kilómetros). Una frecuencia combinada requiere definir regla **OR o AND** y seguimiento de ambos umbrales.
- La programación se ejecutará mediante scheduler Laravel + comando idempotente, con identificador único del evento `(plan_id, ocurrencia_programada)`; cambios de frecuencia aplican a futuros trabajos, no reescriben los históricos.
- Los 86 registros «Por definir», «Bimensual» y los mixtos deben normalizarse/ratificarse antes de activar programación; pueden importarse como borradores inactivos.
- La matriz anual se representa en calendario real, no como 4 semanas fijas por mes.

### 4.3 Correctivo y tickets

Ticket → triage y prioridad → asignar área/responsable → abrir orden correctiva relacionada → ejecución y evidencia → resolución, recepción y costo → cierre. Un ticket puede existir sin orden hasta su análisis; vinculación a equipo opcional, excepto cuando el caso exija identificación. Preservar fechas de reporte, respuesta y resolución.

### 4.4 Proyecto / obra

Solicitud y alcance → presupuesto y modalidad interna/externa/mixta → aprobación → contrato(s) cuando aplique → hitos, entregables y responsables por parte ejecutora → avance físico/financiero y pagos → conformidad/recepción → cierre. **Mixto** exige asignación por actividad/hito a actor interno o proveedor para atribuir costos y avances, no solo un campo de texto.

### 4.5 Recursos

Las reservas se vinculan a una orden y opcionalmente actividad del mismo trabajo. Exclusivos: evitar solapamiento; por cantidad: respetar máxima ocupación simultánea. No permitir entrega fuera del período autorizado (propuesta pendiente de integrar). Iniciar mantenimiento/fuera de servicio exige resolver reservas pendientes; cancelar actividad cancela reservas pendientes y bloquea si tiene uso activo. Estas son **decisiones propuestas**, pendientes de implementar/probar en el M5 antiguo; no afirmar que ya funcionan.

### 4.6 Presupuestos y costos

Distinguir **estimado**, **presupuesto aprobado**, **comprometido**, **gasto incurrido**, **pagado** y **costo final**. Guardar moneda ISO por documento y reglas de conversión explícitas si llega a existir multimoneda; para MVP elegir una moneda configurada para la empresa (no fijar un tipo de cambio). Gastos con factura/evidencia opcional según política y desglose por trabajo, proceso, activo y ejecutor. Pago vinculado a obligación/gasto; ningún pago contabiliza un segundo gasto. `desviacion = presupuesto_aprobado - gasto_real`, y `saldo_por_pagar = gasto_reconocido - pagos_aplicados`, atendiendo anulaciones.

### 4.7 Historial para predictivo

Guardar fallas, fecha, horas fuera de servicio, códigos/tipos de incidencia, intervenciones, mediciones, lecturas de uso y costo. **La predicción automática se pospone** hasta contar con datos suficientes; ofrecer históricos, tendencias y exportación en M11.

## 5. Roles, autorización y segregación de funciones

Se conservan cuatro roles existentes: Administrador, Supervisor, Operador, Auditor. Los permisos de negocio se amplían con `procesos.*`, `activos.*`, `catalogo.*`, `ordenes.*`, `mantenimiento.*`, `tickets.*`, `proyectos.*`, `contratos.*`, `presupuestos.*`, `gastos.*`, `pagos.*`, `informes.*`, `aprobaciones.*`, `recepciones.*`. El rol no concede automáticamente acceso a todos los procesos o registros; deben aplicarse alcance por áreas, asignación, propietario, proveedor y confidencialidad.

| Operación | Administrador | Supervisor | Operador | Auditor |
|---|---|---|---|---|
| Configurar procesos/subáreas/activos | Sí | Consultar y operar según autorización | Consultar lo asignado | Consultar autorizado |
| Crear y gestionar órdenes | Global | Sus procesos/áreas | Atender asignaciones | Solo lectura |
| Registrar tickets | Sí | Sí, en alcance | Sí, según acceso y permisos | Solo lectura |
| Gestionar contratos/presupuestos | Por autorización | Solicitar/registrar en alcance, conforme política | No aprobar gastos | Solo lectura |
| Aprobar trabajos y pagos | **Rol ≠ autorización automática**; exigir permiso y regla de separación | Solo designado y dentro de límite | No | No |
| Cierre técnico | Autorizado | Supervisor o revisor designado | Aporta evidencias | Verifica registros |
| Auditoría | Ver según permiso, nunca editar | Historial de sus trabajos | Propio | Lectura autorizada |

Reglas de segregación a ratificar: quien solicita un gasto no lo aprueba automáticamente; responsable de ejecución no certifica unilateralmente la conformidad del mismo entregable; si por tamaño de empresa se permiten excepciones, deben ser explícitas, auditadas y autorizadas.

## 6. Arquitectura técnica y operación

- **Monolito modular Laravel 12 / PHP 8.4** con Blade, Tailwind CSS 4, Vite, Eloquent, Form Requests, Actions, Queries y Policies; reutilizar organización actual.
- **SQLite local** para desarrollo y pruebas aisladas en memoria; **Percona Server for MySQL 8.4** como objetivo de producción. Evitar expresiones SQL específicas sin pruebas cruzadas; validar índices, collation, transacciones, `lockForUpdate`, duplicados y capacidad de reservas con concurrencia paralela real.
- **Nginx/CloudPanel sobre Ubuntu 24.04 en Oracle Cloud** como despliegue previsto, sin tocar el `main`/Dploy actualmente desplegado durante la reestructuración.
- **Archivos privados** en disco `privado` con `SIGO_ARCHIVOS_PRIVADOS_RUTA` opcional; para producción usar directorio compartido fuera de releases, con backups y descargas autorizadas; nunca URL pública directa.
- **Agenda:** Laravel Scheduler + tareas idempotentes, control de concurrencia y registro de eventos; si se programa recurrencia, asegurar ejecución del scheduler en producción solo después de pruebas.
- **Zonas horarias:** persistir instantes en UTC, mostrar horarios según zona de organización (referencia de las pruebas actuales `America/Tegucigalpa`); las fechas civiles de mantenimiento deben mantenerse como DATE sin conversiones que alteren el día. Configuración aprobada por organización.
- **Auditoría:** incluir actor, acción, entidad, cambios permitidos, tiempo y resultado; no guardar valores de contraseñas, tokens, adjuntos ni motivos sensibles en bitácora genérica. Textos completos, si son necesarios, en historial protegido del expediente.
- **Seguridad:** sesiones, CSRF, hashing de contraseñas, tokens temporales, validación MIME/archivo, políticas de objeto y filtros consistentes entre API, lista, detalle, descarga y exportación.
- **Navegación y UX:** rutas protegidas y filtros server-side; estados vacíos, errores claros, confirmaciones, accesibilidad con teclado y diseño responsivo. Stitched HTML/PNG son prototipos, no implementación.
- **Respaldos:** incluir BD + documentos privados; ensayar restauración de una copia aislada; rollback aplicativo no implica rollback de información financiera.

## 7. Estrategia de transición desde el código existente

**No renombrar físicamente en masa** `operaciones`, `actividades`, `tareas`, `areas`, `users`, `eventos_auditoria` ni alterar migraciones históricas ejecutadas. Cambiar etiquetas de UI y construir tablas complementarias con `nullable` donde se necesite compatibilidad, índices y validaciones; poblar/backfill de forma controlada.

| Viejo módulo y estado | Nuevo destino | Adaptación |
|---|---|---|
| M1 (completo) | M1 | Reusar autenticación, roles, invitaciones, Policies, auditoría. |
| M2 (completo) | M2 | `areas` como unidades administrativas; añadir `procesos`, `subareas`, responsables y políticas. |
| M3 (completo) | M5 | `operaciones` como órdenes, nuevas relaciones con proceso/activo/tipo y aprobación. |
| M4 (completo) | M4 + M5 | `actividades`/`tareas` como instancias; añadir catálogo, periodicidades, planificación y preservar evidencias. |
| M5 previo (no integrado) | M9 | Revisar el árbol local, los cambios sin commit y ajustes de reservas antes de reaprovechar. |
| M6–M8 anteriores (no desarrollados) | M7, M11 y transversales | Rediseñar antes de programar. |

**Protección del trabajo local:** la rama estable informada es `feature/sigo` en `87c949b`; los cambios pendientes de M5 no deben perderse. Una opción es crear un *worktree* aparte desde ese commit para documentación y nueva arquitectura, dejando la carpeta Windows original intacta. No ejecutar automáticamente `git reset --hard`, `git clean`, `migrate:fresh`, `migrate:refresh` ni `migrate:rollback` sobre datos reales.

**Fases de cambio de datos:** (i) snapshot y pruebas, (ii) migraciones aditivas, (iii) transformaciones opt-in/seeders de prueba, (iv) consultas adaptadas por features, (v) smoke tests M1–M4, (vi) pruebas Percona aislado, (vii) despliegue controlado y plan de reversión. La base `sigo` de CloudPanel no debe recibir migraciones sin verificar su uso, respaldos y aislamiento.

## 8. Decisiones abiertas que requieren al asesor

1. Alcance exacto de jerarquía de procesos: un nivel de subárea o múltiples niveles.
2. Tipo y alcance de activo; atributos obligatorios de ficha técnica, ubicaciones y mediciones de uso.
3. Semántica precisa de `bimensual`, combinaciones de frecuencias y programación por uso/tiempo (OR/AND).
4. Reglas de autorización: permisos, niveles de firma, umbrales monetarios y cambios que requieren reaprobar.
5. Definición de meta, criterio de cumplimiento y recepción conforme por tipo de trabajo.
6. Políticas de pagos parciales, anticipo, garantías y moneda de reporte.
7. Tratamiento de contratos mixtos y responsabilidades por hito/actividad.
8. Retención de historial, documentación y nivel de privacidad de costos y contratos.
9. SLA y escalamiento para tickets: opcional si no lo exige el asesor.
10. Exigencia del cierre financiero: pago completo, obligación reconocida o conciliación documentada (no asumir un solo criterio).
11. Si las altas de procesos nuevos deben ser autorizadas y si existirá lista de procesos favoritos.
12. Alcance de exportaciones PDF/XLSX y aprobación de sus formatos.

## 9. Criterio de aceptación de arquitectura

Se considerará validada cuando: (a) cada requerimiento de [REQUERIMIENTOS_SIGO.md](REQUERIMIENTOS_SIGO.md) tenga dueño y prueba, (b) el asesor ratifique los puntos críticos abiertos, (c) exista prueba de nuevo proceso/activo/actividad sin tocar código, (d) una obra sin activo y un proceso sin subárea funcionen, (e) el historial no desaparezca tras inactivar, (f) la misma orden no duplique gastos o pagos, (g) autorización y conformidad bloqueen ejecuciones/cierres indebidos y (h) M1–M4 sigan pasando sus pruebas en la rama de desarrollo.
