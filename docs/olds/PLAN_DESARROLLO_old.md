# Plan de desarrollo de SIGO 1.0

## Objetivo y supuestos

Entregar un MVP demostrable en **cuatro semanas, aproximadamente 20 días laborables**, contados desde la autorización de implementación y la validación de las decisiones pendientes. Es una estimación de trabajo, no una fecha comprometida de producción.

Supuestos: una persona dedicada al desarrollo, contraparte disponible para resolver dudas en un día laborable, alcance congelado al terminar la primera semana y datos exclusivamente ficticios para demostración. Se reutiliza Laravel, Blade, Tailwind y Vite; no se integra infraestructura externa. La preparación documental actual queda fuera de esos 20 días.

El MVP implementa versiones sencillas de las 25 vistas de referencia, reutilizando formularios para crear/editar. No reproduce todos los widgets de Stitch. Incluye los ocho módulos definitivos y los cuatro roles definidos en [arquitectura](ARQUITECTURA_SIGO.md), más notificaciones internas y auditoría como servicios transversales. Las pantallas 24/25 conservan sus funcionalidades y permisos sin ocupar un módulo principal. Tareas relacionadas, reservas con períodos/conflictos/cancelación e informe real de operaciones en PDF y XLSX son alcance esencial; CSV es adicional y opcional.

## Alcance demostrable por módulo

| Módulo | Entrega mínima | Fuera del primer mes |
| --- | --- | --- |
| M1 Usuarios, roles y permisos | Login/logout, recuperación local, perfil, CRUD limitado de usuarios, activación, cuatro roles fijos y autorización en servidor. | SSO, 2FA, licencias, roles a medida, invitaciones externas y envío de contraseñas. |
| M2 Áreas organizacionales | Crear/editar/consultar/desactivar áreas y asignar supervisor e integrantes. | Presupuestos, jerarquías complejas y pertenencia secundaria. |
| M3 Operaciones | Listar/filtrar, crear/editar y consultar operación, planificar, ejecutar y cerrar con reglas. | Planificación automática, Gantt, aprobaciones multinivel y contabilidad. |
| M4 Actividades y tareas | Actividades por operación y lista de tareas relacionadas por actividad, responsable heredado, avance, notas y evidencias privadas. | Cuadrillas múltiples, dependencias complejas entre tareas, firmas, geolocalización, Kanban y medición de horas. |
| M5 Recursos y reservas | Catálogo individual/por cantidad; reservar por período, validar disponibilidad/conflictos, cancelar con motivo, asignar y liberar. | Calendario gráfico, préstamos entre áreas, telemetría y mantenimiento preventivo. |
| M6 Incidencias y evidencias | Registrar, asignar, dar seguimiento, resolver y cerrar incidencia vinculada, con carga y descarga autorizada de evidencias. | SLA y escalamiento automático, análisis de causa raíz y protocolos industriales. |
| M7 Dashboard e indicadores | Panel básico y resumen de indicadores reales según permisos, área y período. | BI predictivo y diseñador de métricas. |
| M8 Informes PDF y Excel | Un informe real de operaciones con filtros y permisos, previsualización y descarga en PDF y XLSX. CSV opcional. | Informes programados, diseñador de plantillas, informes adicionales e historial archivado de archivos. |

| Servicio transversal | Entrega mínima | Fuera del primer mes |
| --- | --- | --- |
| Notificaciones internas (24) | Avisos por asignación/resolución, bandeja personal, leídas/no leídas y marcar leídos. | WebSocket, SMS/push, correo externo y alertas programadas. |
| Bitácora de auditoría (25) | Registrar accesos, cambios, transiciones y exportaciones; consulta filtrada y detalle permitido para Administrador/Auditor, sin edición. | Sellado criptográfico y retención automatizada. |

## Calendario y criterios de salida

| Semana / días | Trabajo y dependencias | Demostración y criterio verificable |
| --- | --- | --- |
| 1 / 1–5 | D1: concretar reglas, permisos, esquema y estrategia PDF/XLSX; fijar uso de `C:\php84\php.exe`. D2–3: M1 y layout, autenticación, validaciones y Policies; núcleo transversal de auditoría. D4: M2. D5: pruebas de roles, recuperación e inactivos, correcciones y datos ficticios. | Administrador registra un área y usuarios. Cada rol inicia sesión; Operador no puede administrar usuarios ni consultar un área ajena alterando la URL. Recuperación usa enlace temporal local. Desactivar una cuenta impide continuar operando. La estrategia de generación real PDF/XLSX está definida para M8. |
| 2 / 6–10 | D6–7: M3, filtros y transiciones. D8–9: M4, actividades con tareas relacionadas, avance, notas y archivos privados. D10: recorrido y pruebas integradas. Requiere usuarios/áreas y permisos terminados. | Supervisor crea actividades y sus tareas. Operador completa tareas solo de sus actividades y adjunta evidencia. Auditor consulta sin modificar negocio. Se rechazan fechas inválidas, tareas de actividad ajena y cierre con tareas pendientes. |
| 3 / 11–15 | D11–12: M5, reservas por período, conflictos, cancelación y uso/liberación transaccional. D13–14: M6 y evidencias/seguimientos, reutilizando carga privada. D15: integrar bandeja de notificaciones y vista transversal de auditoría; comprobar reservas, rollback y alcance por área. | Reservar funciona con capacidad suficiente; un solapamiento o cantidad excesiva se rechaza sin escrituras parciales. Cancelar libera capacidad y conserva historia; recursos en uso requieren liberación. La incidencia notifica al responsable y queda auditada. |
| 4 / 16–20 | D16: M7, agregados coherentes con filtros. D17–18: M8, consulta común y exportaciones reales PDF/XLSX, pruebas de permisos/contenido y revisión visual de archivos. D19: recorrido completo, accesibilidad/móvil y correcciones prioritarias. D20: margen final, documentación, ensayo aislado de instalación si se autoriza y demostración. | PDF y XLSX se abren correctamente y contienen las mismas operaciones autorizadas para idénticos filtros y datos; paginación PDF legible y celdas XLSX correctas. El flujo completo incluye tareas y cancelación de reservas. No hay acceso cruzado entre áreas ni auditoría editable. Compilación y pruebas acordadas pasan. |

Las pruebas se escriben junto al módulo; los días de verificación integran el trabajo. La estimación de un mes exige una lista simple de tareas, reservas sin calendario gráfico y una sola plantilla de operaciones para los dos formatos. Si un criterio de salida falla, corregir antes de agregar funciones secundarias. Reducir gráficos y adornos antes de revisar el plazo; no retirar tareas, reservas/cancelación, PDF/XLSX, autorización, integridad o trazabilidad para cumplir la fecha. Dependencias o requisitos técnicos adicionales de los exportadores se evaluarán durante implementación autorizada, sin instalarlos ahora.

## Guion de demostración final

1. Administrador entra y muestra dos áreas y cuentas ficticias para los cuatro roles; el alta no publica contraseñas en repositorio o correo.
2. Supervisor crea una operación de su área, con objetivo, prioridad y fechas, dos actividades para un Operador y tareas relacionadas dentro de una actividad.
3. Supervisor reserva un recurso individual por período; una segunda reserva solapada se rechaza. Cancela una reserva futura con motivo y verifica que su capacidad vuelve a estar disponible sin perder el historial. Se demuestra también disponibilidad por cantidad y activación de una reserva para su uso.
4. Operador ve su asignación y el aviso, completa tareas, registra avance y una evidencia privada. Una URL de actividad/tarea ajena se deniega; la descarga del adjunto también exige permiso.
5. Operador reporta una incidencia en su operación. Supervisor la asigna, registra atención, resuelve y cierra; se consultan los seguimientos y el aviso.
6. Se completan tareas y actividades, se libera el recurso y se cancelan reservas futuras restantes antes de que Supervisor cierre la operación. Un intento anterior de cierre incompleto se había rechazado.
7. Supervisor exporta el informe de operaciones filtrado a PDF y XLSX y abre ambos: solo aparecen registros de sus áreas. Auditor genera el informe global, consulta indicadores y ve la bitácora de cambios/exportaciones; no puede editar negocio ni auditoría. Operador no puede generar ni descargar estos informes. Se comprueba equivalencia entre previsualización, PDF y XLSX sobre los mismos filtros y datos; CSV es una demostración opcional.

## Definición de terminado

- Funcionalidad y etiquetas en español, sin botones que simulen acciones inexistentes. Formularios con errores, estados vacíos, paginación y navegación por teclado; revisión móvil de las vistas esenciales.
- Validación en servidor y Policies para los cuatro roles, alcance de área/asignación y usuario activo. Pruebas negativas de URLs, descargas y exportaciones.
- Datos ficticios reproducibles en entorno aislado. Aprovisionamiento inicial sin claves fijas ni cambios automáticos en bases existentes.
- Actividades y tareas persistidas y relacionadas, con permisos y reglas de cierre. Reservas con períodos válidos, conflictos concurrentes y límites de cantidad; cancelación libera capacidad conservando motivo/historial. No duplicar ocupación al activar una reserva. Auditoría excluye secretos y no se puede editar desde la aplicación.
- M8 genera al menos un informe real de operaciones en **PDF y XLSX**, con filtros de fecha de creación, área, estado y supervisor. Ambos formatos incluyen todas las filas autorizadas filtradas, no solo la página visible. Probar resultados vacíos, caracteres españoles, tipos de celda, inyección de fórmulas, paginación PDF, permisos de generación/descarga y equivalencia con la consulta. Revisar el PDF visualmente y abrir el XLSX con una herramienta compatible. CSV no satisface estos criterios por sí solo.
- Notificaciones internas con acceso exclusivo al destinatario y bitácora filtrable para Administrador/Auditor, conservando las pantallas 24 y 25. Verificar que cambiar un ID no exponga avisos o eventos ajenos al alcance permitido.
- Pruebas relevantes aprobadas con SQLite en memoria, estilos PHP revisados, assets compilados y `git diff --check` limpio. Ejecución de pruebas/instalación solo cuando su alcance esté autorizado.
- README actualizado, recorrido de demo reproducible y limitaciones registradas. No se exige despliegue, envío de correo externo ni conectividad cloud para aceptar el MVP.

## Pendientes antes del primer módulo

| Pendiente | Propuesta lista para decidir | Efecto en implementación |
| --- | --- | --- |
| Inicio de fase funcional | Autorizar implementación M1; la autorización actual cubre preparación. | Permite modificar código y definir el alcance de futuras migraciones/pruebas. No concede por sí sola acceso al `.env` ni a bases existentes. |
| Uso del entorno confirmado | PHP 8.4.28 está en `C:\php84\php.exe`; usarlo explícitamente o mediante PATH solo de sesión cuando se autorice ejecutar PHP. | No requiere cambiar PHP 8.2 global ni reinstalar PHP; confirmar herramientas sobre ese ejecutable al iniciar desarrollo. |
| Roles y alcance | Cuatro roles fijos; un área principal; Supervisor con áreas a cargo; Auditor global de solo lectura de negocio. | Modelo, Policies y pruebas desde M1/M2. |
| Primer administrador | Comando interactivo local o mecanismo de invitación de un solo uso; sin credenciales por defecto ni registro público. | Acceso inicial reproducible sin secretos en código. |
| Autenticación | Sesión web Laravel, recuperación por token y correo local `log`; sin SSO/2FA en MVP. | Elegir implementación compatible con Blade y acordar política de contraseña. |
| Reglas operativas de detalle | Concretar estados/cierre, tareas con responsable heredado, avance derivado y períodos/cancelación de reservas según arquitectura. La inclusión de tareas y reservas ya está definida. | Evita desarrollar formularios con reglas incompatibles sin reabrir el alcance esencial. |
| Archivos y organización | JPG/PNG/PDF, 10 MB por archivo; confirmar nombre institucional y zona de presentación `America/Tegucigalpa`. | Validaciones, almacenamiento, traducciones y datos ficticios. |
| Incidencias y métricas | Actividad opcional, operación obligatoria; confirmar reglas de datos y fórmulas de indicadores. | Ajusta maqueta 20 y concreta cálculos de M7. |
| Exportadores M8 | Definir bibliotecas compatibles con PHP 8.4.28 y plantilla única de operaciones para PDF/XLSX durante una fase autorizada. Los dos formatos y filtros/permisos son obligatorios. | Anticipar requisitos de extensiones, licencias y memoria; no instalar ni actualizar dependencias en la revisión documental. |
| Versionado de entrega | Revisar estos documentos y `package-lock.json` antes de autorizar su incorporación/commit; mantener Stitch ignorado. | Instalaciones futuras pueden usar `npm ci` con el lock entregado. |

## Riesgos y respuesta

| Riesgo | Respuesta dentro del mes |
| --- | --- |
| Tomar todas las promesas de Stitch como requisitos | Usar el mapa para distinguir contenido MVP de funciones aplazadas; registrar cambios de alcance. |
| Variación de permisos o multiárea tardía | Cerrar la matriz en D1 y cubrirla con pruebas antes de construir operaciones. |
| Disponibilidad concurrente de recursos | Mantener validación transaccional y pruebas de conflicto; revisar nuevamente al elegir motor de producción. Pendiente en Percona MySQL 8.4 (ver abajo). |
| Generación PDF/XLSX y tiempo de revisión | Elegir estrategia en semana 1; dedicar D17–18 a ambos formatos y sus verificaciones. Mantener una plantilla y filtros comunes; si el esfuerzo supera la estimación, revisar plazo sin sustituir formatos por CSV. |
| Agenda limitada de validación funcional | Hacer una demo semanal y dejar decisiones explícitas; ajustar estimación si falta dedicación o aumenta alcance. |
| Falta de servicios externos | Demostrar con archivos privados, notificaciones internas y correo local; no hacer depender la demo de servicios cloud. |

### Prueba de concurrencia de M5 pendiente en Percona MySQL 8.4

Las pruebas automáticas usan SQLite en memoria, que serializa las escrituras e ignora `lockForUpdate`; solo verifican que las acciones revaliden la capacidad dentro de la transacción. El diseño para InnoDB (`REPEATABLE READ`) es:

- Orden global de bloqueos: operación → actividad(es) → recurso(s) por id ascendente → reservas. Toda escritura de reservas bloquea antes la operación y la fila del recurso.
- Disponibilidad, entregas, cancelaciones en cascada, cierre y reprogramaciones leen reservas con lectura bloqueante (`FOR UPDATE`), que devuelve la última versión confirmada y no la instantánea de la transacción.

Antes de producción, en una base de pruebas Percona 8.4 aislada (nunca la de producción):

1. Dos sesiones `BEGIN`; ambas reservan el mismo recurso individual en períodos solapados: la segunda espera el bloqueo del recurso y, al confirmar la primera, se rechaza.
2. Lo mismo con un recurso por cantidad cuyo total se superaría solo con la suma de ambas.
3. Entrega concurrente de dos reservas que exceden lo disponible: solo una pasa a «en uso».
4. Cancelar una operación o actividad mientras otra sesión entrega una de sus reservas: no quedan reservas en uso en una entidad cancelada.
5. Repetir 1–4 con un script de carga en paralelo (por ejemplo, varias peticiones simultáneas a `recursos.reservas.store`) y revisar `SHOW ENGINE INNODB STATUS` en busca de interbloqueos y esperas de bloqueo.

Esta entrega no ejecuta el plan ni modifica lógica, bases o infraestructura. No se han hecho commits, pushes ni merges.
