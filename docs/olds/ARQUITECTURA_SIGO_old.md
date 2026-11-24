# Arquitectura de SIGO 1.0

Fecha de preparación: 23 de noviembre de 2026. Estado: arquitectura general aprobada y alcance corregido por el usuario; ocho módulos definitivos. Las reglas de detalle indicadas como propuestas se concretarán antes de su implementación.

## Base y límites

El repositorio contiene el esqueleto Laravel, `User` y migraciones de usuarios/sesiones, caché y trabajos. Laravel está fijado a 12.70.0. El usuario confirma PHP 8.4.28 en `C:\php84\php.exe` y SQLite funcionando. Las futuras ejecuciones autorizadas usarán ese binario o un PATH ajustado solo en la sesión, sin modificar PHP 8.2 globalmente. Esta revisión es documental: no requiere ejecutar PHP, inspeccionar bases ni leer `.env`.

Las 25 pantallas Stitch son la referencia visual. La estructura de ocho módulos y las funcionalidades esenciales las define la instrucción del usuario y prevalecen sobre rótulos o limitaciones de las maquetas. Los cuatro roles aparecen explícitamente en las pantallas 05 y 06. Los nombres de personas, Nova, sedes, monedas, normas y cifras son ejemplos, no requisitos institucionales confirmados.

SIGO 1.0 se plantea como monolito modular con renderizado Blade, Tailwind CSS 4 y assets Vite. SQLite sirve al desarrollo y a la demostración local. No se decide infraestructura ni motor de producción en esta etapa.

## Los ocho módulos

| ID | Módulo | Responsabilidad y datos propios propuestos | Pantallas |
| --- | --- | --- | --- |
| M1 | Usuarios, roles y permisos | Inicio/cierre de sesión, recuperación, perfil, altas, desactivación y permisos de los cuatro roles de `User`. | 01–03, 05–07 |
| M2 | Áreas organizacionales | Catálogo organizacional, integrantes, supervisor y estado de cada área. | 08–09 |
| M3 | Operaciones | Objetivo, área responsable, supervisor, prioridad, fechas y ciclo de vida de la operación. | 10–12 |
| M4 | Actividades y tareas | Actividades de una operación y tareas relacionadas, responsable, fechas, avance, comentarios y evidencias privadas vinculadas. | 13–15 |
| M5 | Recursos y reservas | Catálogo individual/por cantidad; reservas con períodos, disponibilidad, conflictos, cancelación, asignación y liberación. | 16–18 |
| M6 | Incidencias y evidencias | Reporte vinculado a operación, responsable, gravedad, seguimiento, resolución y evidencias privadas. | 19–21 |
| M7 | Dashboard e indicadores | Panel general e indicadores calculados sobre datos autorizados; sin duplicar la fuente operativa. | 04, 22 |
| M8 | Informes PDF y Excel | Consulta filtrada y generación real de al menos un informe de operaciones en PDF y XLSX, con permisos; CSV adicional opcional. | 23 |

## Servicios transversales

| Servicio | Responsabilidad conservada | Pantalla | Permisos |
| --- | --- | --- | --- |
| Notificaciones internas | Avisos por asignación/resolución, bandeja personal, leídas/no leídas y marcar como leído; enlaces con autorización. | 24 | Los cuatro roles, únicamente sus notificaciones. |
| Bitácora de auditoría | Accesos relevantes, cambios, transiciones y exportaciones; filtros, detalle de cambios permitido y consulta sin edición. | 25 | Administrador y Auditor consultan global; Supervisor/Operador ven el historial operativo autorizado en sus detalles. Ningún rol edita o borra la bitácora. |

Total: **23 pantallas de los ocho módulos y 2 de servicios transversales = 25**, todas con una responsabilidad identificada. Los servicios conservan su funcionalidad y no cuentan como módulos principales. M1/M2 dan soporte al flujo M3 → M4 → M5/M6; M7 y M8 consultan resultados y comparten definiciones de filtros/agregados cuando corresponda. Los detalles de operación pueden mostrar información de otros módulos sin asumir su lógica.

## Cuatro roles y alcance

Propuesta MVP: un rol por usuario y un área principal; un Supervisor puede tener varias áreas explícitamente a cargo. Las áreas secundarias de la maqueta 06 quedan para después. El Auditor tiene lectura global en el MVP; ratificar si se necesita limitarla por áreas. El cargo laboral no otorga permisos.

| Capacidad | Administrador | Supervisor | Operador | Auditor |
| --- | --- | --- | --- | --- |
| Perfil y contraseña propios | Sí | Sí | Sí | Sí |
| Crear usuarios, asignar rol/área, activar/desactivar | Global | No | No | No |
| Áreas | Administrar | Consultar las supervisadas y sus integrantes mínimos | Consultar su área, datos mínimos | Consultar global, sin datos sensibles |
| Operaciones | Administrar global | Crear, planificar y cerrar en áreas a cargo | Consultar las vinculadas a sus asignaciones | Consultar global |
| Actividades y tareas | Administrar global | Crear, asignar y supervisar actividades y sus tareas en sus áreas | Actualizar avance, tareas y evidencias de sus actividades; no reasignar | Consultar global |
| Recursos y reservas | Administrar global | Registrar recursos, reservar, cancelar reservas, asignar/liberar los de sus áreas a operaciones de ese alcance | Consultar los vinculados a sus actividades/tareas; no gestionar reservas | Consultar global |
| Incidencias | Administrar global | Asignar, resolver y cerrar en sus áreas | Reportar en operaciones asignadas y aportar seguimiento cuando sea reportante o responsable | Consultar global |
| Panel e indicadores | Global | Sus áreas | Resumen de su trabajo | Global |
| Informes PDF/XLSX y CSV opcional | Generar/descargar global | Generar/descargar de sus áreas | No en MVP | Generar/descargar global |
| Notificaciones | Solo las propias | Solo las propias | Solo las propias | Solo las propias |
| Bitácora de auditoría | Consultar global | Historial operativo de su alcance, sin bitácora global | Historial de sus registros autorizados | Consultar global |
| Editar/borrar auditoría | No | No | No | No |

El Auditor puede editar su perfil y marcar sus avisos como leídos; su acceso de solo lectura se refiere a los datos de negocio. El Administrador no recibe acceso a contraseñas ni capacidad de alterar auditoría. Ningún rol sustituye las comprobaciones de propiedad, área y cuenta activa en el servidor.

## Entidades y relaciones propuestas

Los siguientes nombres son de diseño, no tablas ya creadas salvo `users`. No se preparan ni ejecutan migraciones en esta entrega.

| Relación | Cardinalidad y regla |
| --- | --- |
| Área → usuarios | Un área tiene varios usuarios; cada usuario operativo tiene un área principal. Administrador/Auditor pueden no tenerla. |
| Supervisor ↔ áreas | Relación N:M explícita de supervisión (`area_supervisor`), separada del área principal del usuario. Solo usuarios activos con rol Supervisor; Administrador actúa por permiso global. |
| Área → operaciones | Un área tiene muchas operaciones; cada operación pertenece a una sola área y tiene un supervisor habilitado para ella. |
| Operación → actividades | Una operación tiene cero o muchas actividades; cada actividad pertenece a una sola operación y tiene un responsable activo. |
| Actividad → tareas | Una actividad tiene cero o muchas tareas simples (`tareas`, con `actividad_id`); cada tarea pertenece a una sola actividad. En MVP hereda responsable y alcance de la actividad, con título, orden, estado y fechas dentro del período de la actividad. No es un sinónimo de actividad ni un nivel adicional de operación. |
| Usuario → actividades | Un usuario puede tener muchas asignaciones; en el MVP cada actividad tiene un responsable principal del área de la operación. Cuadrillas secundarias se aplazan. |
| Área → recursos | Un recurso pertenece a un área custodio; no se permite préstamo entre áreas en el MVP. |
| Recurso ↔ operación | N:M mediante `reservas_recursos`, con recurso, operación, cantidad, inicio/fin, estado, autor y fechas de cancelación/liberación. Puede asociar una actividad de esa operación. La asignación efectiva usa la misma reserva en estado en uso, sin descontar capacidad dos veces. |
| Operación → incidencias | Una incidencia requiere una operación. Actividad opcional de esa misma operación; esta simplificación respecto a la pantalla 20 debe ratificarse. |
| Incidencia → usuarios/seguimientos | Un reportante, un responsable de atención opcional hasta su asignación y muchos seguimientos con autor. |
| Actividad/incidencia → evidencias | Cada evidencia privada pertenece a un registro de uno de estos módulos, con autor, ruta, MIME y tamaño. No se publica como URL directa. |
| Usuario → notificaciones | Un destinatario por registro, con fecha de lectura. El enlace al objeto vuelve a validar permisos. |
| Acción → evento de auditoría | Evento con actor opcional (fallo de acceso), módulo, entidad/ID, fecha UTC, resultado y cambios permitidos. Conserva referencias históricas si el actor se desactiva. |

```mermaid
flowchart LR
    U[Usuarios, roles y permisos M1] --> A[Áreas organizacionales M2]
    A --> O[Operaciones M3]
    U --> O
    O --> T[Actividades y tareas M4]
    T --> TA[Tareas de una actividad]
    A --> R[Recursos y reservas M5]
    R --> AS[Reservas y uso efectivo]
    O --> AS
    T --> AS
    O --> I[Incidencias y evidencias M6]
    T --> I
    O --> Q[Dashboard e indicadores M7]
    T --> Q
    R --> Q
    I --> Q
    O --> F[Informes PDF y Excel M8]
    O --> E[Eventos confirmados]
    T --> E
    TA --> E
    AS --> E
    I --> E
    U --> E
    A --> E
    F --> E
    E --> N[Notificaciones internas - transversal]
    E --> B[Bitácora de auditoría - transversal]
```

El diagrama muestra dependencias funcionales; la tabla anterior define cardinalidades. M7, M8 y los servicios transversales consultan registros con el mismo alcance de autorización de su fuente. Cada servicio selecciona los eventos pertinentes: una exportación se audita, sin exigir un aviso interno por cada consulta.

## Reglas de negocio del MVP para ratificar

| Entidad | Estados propuestos | Reglas |
| --- | --- | --- |
| Usuario/área | Activo, inactivo | Desactivar conserva historia. No dejar operaciones activas sin supervisor ni eliminar el último administrador activo. |
| Operación | Borrador → planificada → en ejecución → en revisión → finalizada; cancelada como salida con motivo | Supervisor/Administrador planifica y cierra. En revisión puede regresar a ejecución con motivo. Finalizada/cancelada no admite edición ordinaria. |
| Actividad | Pendiente → en ejecución → completada; cancelada con motivo | Operador asignado actualiza avance y tareas; completar exige 100% y ninguna tarea pendiente. Cancelar corresponde a Supervisor/Administrador. |
| Tarea | Pendiente → completada; cancelada con motivo | Lista simple dentro de la actividad. El responsable de la actividad completa tareas; Supervisor/Administrador crea, edita y cancela. No admitir cambios sobre actividades terminales. |
| Recurso | Disponible, en mantenimiento, fuera de servicio | La disponibilidad se calcula considerando reservas y uso efectivo. Individual: cantidad 1. Por cantidad: ocupación simultánea no mayor que la existencia disponible. |
| Reserva | Reservada → en uso → liberada; reservada → cancelada con motivo | Supervisor/Administrador reserva y cancela en su alcance. Cancelar libera capacidad y conserva historia. Una reserva en uso se libera, no se cancela; estados terminales no se reactivan. |
| Incidencia | Abierta → en atención → resuelta → cerrada | Supervisor/Administrador resuelve y cierra con nota. El responsable operador aporta seguimiento. Reabrir resuelta a en atención requiere motivo; cerrada no se reabre en MVP. |

- Prioridades/gravedades: baja, media, alta y crítica. No introducir P0/P1 ni SLA sin reglas acordadas.
- Fechas de término iguales o posteriores al inicio para operaciones/actividades/tareas; tareas dentro de su actividad y actividades dentro de su operación. Reservas requieren inicio estrictamente anterior al fin. Reprogramaciones con motivo, historia y nueva validación de disponibilidad.
- Reservas en períodos `[inicio, fin)`: dos períodos contiguos no se solapan. Al reservar, reprogramar o activar, validar recurso habilitado, alcance de área, cantidad positiva y capacidad simultánea, en una transacción que impida sobreasignaciones concurrentes. Reservas canceladas/liberadas no bloquean capacidad futura. Si un uso vence sin liberación, se mantiene como ocupación y se rechaza una nueva entrega hasta resolverla. Reservas inmediatas siguen las mismas reglas que las futuras.
- Atraso es una condición calculada por fecha límite vencida y estado no terminal, no un estado que sustituya a “en ejecución”. Las maquetas mezclan ambos conceptos.
- Avance de actividad: con tareas no canceladas, porcentaje de tareas completadas; sin ellas, avance manual 0–100. Cancelar todas las tareas no completa automáticamente una actividad. Avance de operación: media simple de avances de actividades no canceladas; sin actividades, 0%. Para finalizar: al menos una actividad no cancelada, todas completadas, sin incidencias abiertas/en atención ni reservas pendientes o recursos en uso. Una operación cancelada conserva historial, cancela reservas futuras y exige liberar recursos en uso.
- Indicadores usan el mismo filtro de permisos, área y período. Total de operaciones: creadas en el período. Puntualidad: finalizadas en el período cuya fecha real de cierre no supera la fecha límite, dividido por todas las finalizadas en el período; con denominador cero mostrar “Sin datos”. Incidencias abiertas y tareas vencidas son conteos al momento de consulta, rotulados como tales.
- Informe mínimo M8: operaciones filtradas por rango de fecha de creación, área, estado y supervisor; columnas de código, nombre, área, supervisor, fechas, prioridad, avance y estado. Previsualización y exportaciones PDF/XLSX aplican los mismos filtros y permisos sobre todos los resultados filtrados, no solo la página visible. Los archivos incluyen filtros y fecha de generación; con cero resultados presentan encabezados y “Sin datos”. CSV puede añadirse, sin sustituir los dos formatos obligatorios.
- Generación de informes en servidor: PDF legible con encabezados y paginación, XLSX real con hoja de operaciones, fechas/números tipados y texto no confiable tratado como texto. Generación y descarga autorizadas; archivos temporales privados. Auditar actor, formato, filtros permitidos, resultado y cantidad de registros, sin volcar contenido sensible. La selección de bibliotecas se realizará en una fase funcional autorizada; no se instalan dependencias en esta revisión.
- Notificaciones internas MVP: nueva asignación de actividad e incidencia asignada/resuelta, a destinatarios autorizados. Conservar bandeja personal y lectura; sin procesos programados de vencimientos ni entrega externa en el primer mes.
- Auditoría desde M1: accesos relevantes, cambios de usuarios/roles y después escrituras/transiciones de módulos. Auditoría de negocio en la misma transacción; no notificar cambios revertidos. Lectura de bitácora sin edición, sin promesas de firmas digitales o resistencia frente al administrador de la base.

## Organización técnica prevista

| Capa | Ubicación y función |
| --- | --- |
| HTTP | `routes/web.php`, `app/Http/Controllers/<Modulo>/`, `app/Http/Requests/<Modulo>/`; entrada validada y respuestas. |
| Autorización | `app/Policies/` y Gates para facultades globales; filtros de consultas alineados con Policies. |
| Dominio | `app/Actions/<Modulo>/` para casos de uso, `app/Enums/` para estados/roles; no crear capas sin necesidad. |
| Persistencia | `app/Models/`, migraciones/factories futuras; Eloquent y restricciones de base. |
| Lectura | `app/Queries/<Modulo>/` si una consulta de indicadores o informes se reutiliza. |
| Presentación | `resources/views/`, componentes Blade y assets existentes compilados por Vite. |
| Informes M8 | Consulta autorizada común para previsualización, render PDF y escritor XLSX; adaptadores específicos cuando se elijan bibliotecas. |
| Servicios transversales | Notifications y eventos/listeners solo donde se necesiten; bitácora central. Archivos privados reutilizables por M4/M6 y temporales de informes con descarga autorizada. |
| Pruebas | Unit para reglas, Feature para acceso y flujos, SQLite en memoria y servicios simulados. |

## Límites de la primera versión

La demostración cubre un recorrido completo con datos ficticios, permisos reales y persistencia, incluidas tareas relacionadas, reservas con cancelación e informe real de operaciones en PDF y XLSX. Autenticación, cuatro roles, notificaciones internas y auditoría se mantienen. Se aplazan SSO/2FA, multiorganización, presupuesto y contabilidad, certificaciones de seguridad industrial, firmas/biometría, telemetría/IoT, WebSockets, SMS/push, calendarios gráficos complejos, mantenimiento predictivo, inteligencia de negocio avanzada, informes programados y plantillas de informe adicionales. CSV es opcional.

No convertir textos de maqueta sobre cumplimiento ISO, SOC 2, blockchain, retención legal o correo cifrado en afirmaciones del producto. Configuración aparece en el menú, pero no cuenta con pantalla propia entre las 25 y no se incluye como noveno módulo. Las decisiones pendientes están en el [plan](PLAN_DESARROLLO.md).
