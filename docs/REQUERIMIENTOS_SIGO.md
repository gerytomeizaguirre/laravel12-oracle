# SIGO — Especificación de requerimientos actualizada

**Fecha:** 24 de noviembre de 2026
**Estado:** once módulos adoptados; F1.1 y F1.2 autorizadas por el usuario. D-01/D-02 confirmadas para procesos/subáreas y D-03 confirmada parcialmente para activos (sección 11). El resto conserva sus pendientes. Rama `feature/sigo-redisenio`. Las secciones 10, 11 y 12 actualizan la evidencia funcional (F1.3 pendiente de validación).
**Producto:** Sistema Integral de Gestión de Operaciones, Mantenimiento y Proyectos.
**Documentos relacionados:** [ARQUITECTURA_SIGO.md](ARQUITECTURA_SIGO.md), [MAPA_PANTALLAS.md](MAPA_PANTALLAS.md), [PLAN_DESARROLLO.md](PLAN_DESARROLLO.md).

## 1. Alcance y fuentes

El caso solicita un software que centralice planificación, ejecución y seguimiento de mantenimiento preventivo/correctivo, tickets y proyectos internos/externos/mixtos, por área/proceso/subárea/activo, con responsables, metas, periodicidades, avances, evidencias, contratos, pagos, presupuesto y reportes. Complementariamente exige catálogos configurables desde administración y navegación **«¿Qué va a trabajar hoy?»** con proceso → subárea opcional → activo opcional → actividad → acción. El diagrama exige autorización, revisión de conformidad y cierre técnico/financiero.

La especificación anterior cita: `Caso_Practico_Gestion_Operativa_Dinamica.docx`, `Catalogo_Generico_ERP_Gestion_Operativa.xlsx`, `Catalogo_ERP_Dinamico_Referencia.xlsx`, `Matriz_Activos_Criticos_Limpia_Ejemplo.xlsx`, `Flujo_Completo_ERP_Gestion_Operativa.pdf` y código SIGO M1–M4 previamente validado según el usuario. Los originales académicos no fueron revalidados directamente en esta revisión; CASO/DIN/CAT/MATRIZ/FLUJO son procedencia heredada por ratificar con el asesor, no nuevas comprobaciones de sus archivos. Los datos genéricos reportados en la especificación previa (8 procesos, 43 activos-tipo, 345 actividades) **no son límites ni registros reales**. Según esa descripción heredada, no se definen subáreas y la matriz ilustra planificación, sin acreditar ejecuciones ni responsables reales.

**Prioridades:** P0 = indispensable para demostrar el caso completo; P1 = importante, desarrollable tras núcleo; P2 = evolución opcional. Las P0 son una **propuesta de alcance académico** y requieren validación de tiempo con el asesor; no equivalen automáticamente a lo que ya funciona.

**Etiquetas de procedencia:** BASE (SIGO previo), CASO (enunciado), DIN (configuración dinámica), CAT (Excel), MATRIZ (matriz semanal), FLUJO (flujogramas), PROP (diseño sugerido), PEND (solo si lo autoriza el asesor).

## 2. Requerimientos funcionales trazables

Cada RF conserva su ID y criterio. **B** = base existente; **A** = ampliación de base; **N** = nuevo; **R** = preliminar preservado por revisar; **C** = condicional. Son estados de revisión estática/información del usuario, no resultados de pruebas ejecutadas ahora. Las referencias UX/ST remiten al mapa y no demuestran cobertura completa ni backend. D-01–D-12 se definen en la sección 7.

### Directrices académicas normalizadas

Los AC son identificadores internos del alcance comunicado, no numeración original ni citas literales de fuentes académicas. El asesor ratifica correspondencia y prioridades al revisar los originales.

| Directriz | Alcance comunicado / procedencia heredada | Módulos | RF relacionados |
|---|---|---|---|
| AC-01 | Acceso, cuatro roles y responsabilidades (BASE/DIN) | M1 | RF-001–005, RF-104 |
| AC-02 | Organización, procesos configurables y subáreas opcionales (CASO/DIN) | M2 | RF-006–013 |
| AC-03 | Tipo/activo individual e historial técnico (CASO/CAT/DIN) | M3, M6 | RF-014–020, RF-053–054, RF-108 |
| AC-04 | Actividades, metas y periodicidad explícita (CASO/CAT/MATRIZ) | M4, M6 | RF-021–029, RF-048–049 |
| AC-05 | Recorrido dinámico contextual (DIN) | NAV | RF-030–036 |
| AC-06 | Planificar, autorizar, ejecutar, conformar y cerrar (FLUJO/BASE) | M5, M10 | RF-037–047, RF-085–086 |
| AC-07 | Preventivo/correctivo, tickets y seguimiento (CASO/FLUJO) | M6, M7 | RF-048–061 |
| AC-08 | Proyectos internos/externos/mixtos, contratos y entregables (CASO/FLUJO) | M8 | RF-062–071, RF-105 |
| AC-09 | Recursos y reservas con disponibilidad (BASE/PROP) | M9 | RF-072–078 |
| AC-10 | Presupuesto, compromisos, gastos y pagos (CASO/FLUJO) | M10 | RF-079–087 |
| AC-11 | Cumplimiento e informes gerenciales (CASO/PROP) | M11 | RF-088–096 |
| AC-12 | Auditoría, documentos, seguridad y conservación (BASE/DIN/PROP) | SRV | RF-097–103, RF-107 |
| EV-01 | Campo offline y QR propuestos por Stitch; sin obligación académica confirmada | SRV, M3/M5/M7 | RF-106, RF-108 |

RF-027 pasa a P0 por la idempotencia exigida por RF-049; RF-047 a P0 para concordar con RF-034; RF-087 a P0 para registrar dinero con moneda definida. Prioridades sujetas a revisión del asesor. Activar programación por uso requiere antes lecturas RF-019/RF-054. RF-104–108 explicitan recuperación/perfil, externos, offline, documentos y QR sin convertir decoración de Stitch en obligación.

### M1 — Usuarios, roles y permisos

| ID | Prioridad | Requerimiento | Criterio de aceptación | Origen | Módulo / directriz | Diseño contextual (ver cobertura UX) | Código / decisión |
|---|---|---|---|---|---|---|---|
| RF-001 | P0 | Autenticar y cerrar sesión de usuarios activos | Una cuenta válida entra; una desactivada o anónima no accede a rutas privadas. | BASE | M1 / AC-01 | UX-01; anterior 01 | B; — |
| RF-002 | P0 | Administrar cuatro roles fijos | Administrador, Supervisor, Operador y Auditor mantienen sus permisos y alcance. | BASE | M1 / AC-01 | UX-53; ST-04 | B; D-02 |
| RF-003 | P0 | Gestionar cuentas por invitación segura | Alta sin contraseña predeterminada; token temporal de un solo uso. | BASE | M1 / AC-01 | UX-05; anterior 06, ST-03 | B; — |
| RF-004 | P0 | Proteger el último administrador activo | Un cambio de rol/estado no deja cero administradores activos. | BASE | M1 / AC-01 | UX-05,06; ST-02,03 (control backend) | B; — |
| RF-005 | P0 | Restringir consultas por rol, área, proceso y asignación | Acceso directo por ID/descarga/exportación no elude la política. | DIN | M1 / AC-01 | UX-01–06,53; ST-02–04 | A; D-02 |

### M2 — Organización, procesos y subáreas

| ID | Prioridad | Requerimiento | Criterio de aceptación | Origen | Módulo / directriz | Diseño contextual (ver cobertura UX) | Código / decisión |
|---|---|---|---|---|---|---|---|
| RF-006 | P0 | Mantener áreas administrativas separadas de procesos | Se registran estructuras distintas y se enlaza responsable sin fusionar conceptos. | CASO | M2 / AC-02 | UX-07–11; ST-07 | A; D-01/D-02 |
| RF-007 | P0 | Crear, editar y desactivar procesos dinámicos | Un proceso nuevo aparece para usuarios habilitados sin modificar código ni hacer deploy. | DIN | M2 / AC-02 | UX-07–11; ST-07 | N; D-01/D-02 |
| RF-008 | P0 | Admitir número abierto de procesos | Sin límite de ocho ni enumeraciones fijas en PHP. | DIN | M2 / AC-02 | UX-07–11; ST-07 | N; D-01/D-02 |
| RF-009 | P0 | Crear subáreas opcionales bajo un proceso | Un proceso opera con cero o múltiples subáreas. | DIN | M2 / AC-02 | UX-07–11; ST-07 | N; D-01/D-02 |
| RF-010 | P0 | Filtrar subáreas por proceso activo | No se pueden seleccionar subáreas de otro proceso. | DIN | M2 / AC-02 | UX-07–11; ST-07 | N; D-01/D-02 |
| RF-011 | P0 | Gestionar responsables y permisos por área/proceso | Una cuenta no ve procesos fuera del alcance autorizado. | DIN | M2 / AC-02 | UX-07–11; ST-07 | A; D-01/D-02 |
| RF-012 | P0 | Conservar historia al inactivar proceso/subárea | No aparece para nuevas órdenes, pero lo histórico permanece consultable. | DIN | M2 / AC-02 | UX-07–11; ST-07 | N; D-01/D-02 |
| RF-013 | P1 | Buscar, filtrar y paginar procesos y subáreas | Listas devuelven datos persistidos y respetan visibilidad. | PROP | M2 / AC-02 | UX-07–11; ST-07 | N; D-01/D-02 |

### M3 — Activos y equipos

| ID | Prioridad | Requerimiento | Criterio de aceptación | Origen | Módulo / directriz | Diseño contextual (ver cobertura UX) | Código / decisión |
|---|---|---|---|---|---|---|---|
| RF-014 | P0 | Registrar tipos genéricos de activos | Tipos de referencia pueden importarse sin confundirlos con equipos físicos. | CAT | M3 / AC-03 | UX-12 (F) | N; D-03 |
| RF-015 | P0 | Crear activos individuales identificados | Dos equipos del mismo tipo conservan IDs e historiales distintos. | CASO | M3 / AC-03 | UX-12–15; ST-08,20 | N; D-03 |
| RF-016 | P0 | Asociar activo a proceso y subárea opcional | No puede pertenecer a subárea de otro proceso. | DIN | M3 / AC-03 | UX-12–15; ST-08,20 | N; D-03 |
| RF-017 | P0 | Registrar ficha técnica y ubicación | La ficha almacena código, descripción, estado y atributos básicos configurados. | DIN | M3 / AC-03 | UX-12–15; ST-08,20 | N; D-03 |
| RF-018 | P0 | Conservar historial de equipo inactivo | Inactivar no borra intervenciones, tickets, costos ni documentos. | DIN | M3 / AC-03 | UX-12–15; ST-08,20 | N; D-03 |
| RF-019 | P1 | Registrar mediciones/lecturas por activo | Lecturas con fecha, valor y unidad quedan disponibles para análisis histórico. | CASO | M3 / AC-03 | UX-15; ST-08,20 (P) | N; D-03/D-08 |
| RF-020 | P1 | Vincular recurso reservable con activo cuando aplique | Un equipo no necesita tener dos fichas físicas inconsistentes. | PROP | M3 / AC-03 | UX-43; anterior 17 (R) | A (M9.1: vínculo único recurso individual → activo); D-03/D-12 |

### M4 — Catálogo de actividades y planificación periódica

| ID | Prioridad | Requerimiento | Criterio de aceptación | Origen | Módulo / directriz | Diseño contextual (ver cobertura UX) | Código / decisión |
|---|---|---|---|---|---|---|---|
| RF-021 | P0 | Configurar actividades por proceso, subárea, tipo o activo | La actividad aplicable se muestra sin crear código nuevo. | DIN | M4 / AC-04 | UX-16–19; ST-09,11 | N; D-03/D-08 |
| RF-022 | P0 | Definir descripción, meta y criterio de cumplimiento | Una plantilla especifica qué se hace y cómo comprobarlo. | CASO | M4 / AC-04 | UX-16–19; ST-09,11 | N; D-03/D-08 |
| RF-023 | P0 | Definir periodicidad explícita | Almacena regla estructurada de días/semanas/meses/años o uso, no solo texto. | CAT | M4 / AC-04 | UX-16–19; ST-09,11 | N; D-03/D-08 |
| RF-024 | P0 | Permitir actividades sin activo | Un proyecto/trabajo puede asociarse directamente a proceso o subárea. | DIN | M4 / AC-04 | UX-16–19; ST-09,11 | N; D-03/D-08 |
| RF-025 | P0 | Separar plantilla de actividad ejecutada | Editar una plantilla no reescribe registros históricos de actividades. | PROP | M4 / AC-04 | UX-17,26 (control de versión) | N; D-03 |
| RF-026 | P0 | Normalizar frecuencias ambiguas antes de activar | «Por definir», «Bimensual» y combinadas requieren elección explícita. | CAT | M4 / AC-04 | UX-16–19; ST-09,11 | N; D-03/D-08 |
| RF-027 | P0 | Generar agenda periódica idempotente | Ejecutar dos veces el planificador no crea dos órdenes por ocurrencia. | MATRIZ | M6 + M4 / AC-04 | UX-18,30; ST-11 (P) | N; D-08 |
| RF-028 | P1 | Programar por horas/km o fecha | Una lectura de uso puede disparar la próxima actividad según regla aprobada. | MATRIZ | M6 + M4 / AC-04 | UX-18,30; ST-09,11 (P) | N; D-08 |
| RF-029 | P1 | Visualizar calendario mensual y semanal real | Los trabajos muestran fechas reales, sin cuatro semanas fijas por mes. | MATRIZ | M6 + M4 / AC-04 | UX-16–19; ST-09,11 | N; D-03/D-08 |

RF-027–029 se coordinan con M6: M4 define reglas reutilizables; M6 administra planes, ocurrencias y agenda. No se construyen dos planificadores.

### NAV — Inicio dinámico

| ID | Prioridad | Requerimiento | Criterio de aceptación | Origen | Módulo / directriz | Diseño contextual (ver cobertura UX) | Código / decisión |
|---|---|---|---|---|---|---|---|
| RF-030 | P0 | Mostrar «¿Qué va a trabajar hoy?» tras acceder | La pantalla permite iniciar un trabajo desde el contexto de negocio. | DIN | NAV / AC-05 | UX-20–22; ST-01 | N; D-02/D-03 |
| RF-031 | P0 | Recorrer proceso → subárea opcional → activo opcional → actividad → acción | Cada selector depende de los valores anteriores y se valida en servidor. | DIN | NAV / AC-05 | UX-20–22; ST-01 | N; D-02/D-03 |
| RF-032 | P0 | Filtrar activos del proceso/subárea elegidos | Activos ajenos o inactivos no se ofrecen ni se aceptan por POST. | DIN | NAV / AC-05 | UX-20–22; ST-01 | N; D-02/D-03 |
| RF-033 | P0 | Filtrar actividades aplicables al contexto | No se proponen actividades incompatibles ni duplicadas. | DIN | NAV / AC-05 | UX-20–22; ST-01 | N; D-02/D-03 |
| RF-034 | P0 | Permitir crear proyecto u orden sin activo | El formulario conserva proceso/subárea y permite activo_id nulo. | DIN | NAV / AC-05 | UX-20–22; ST-01 | N; D-02/D-03 |
| RF-035 | P0 | Ocultar acciones no autorizadas | Menú y rutas utilizan la misma política de permisos. | DIN | NAV / AC-05 | UX-20–22; ST-01 | N; D-02/D-03 |
| RF-036 | P1 | Permitir consultar el historial desde el recorrido | Se consulta el expediente del activo/proceso sin crear nueva orden. | FLUJO | NAV / AC-05 | UX-15,22; ST-01,08 (P) | N; D-02 |

### M5 — Órdenes de trabajo y ejecución

| ID | Prioridad | Requerimiento | Criterio de aceptación | Origen | Módulo / directriz | Diseño contextual (ver cobertura UX) | Código / decisión |
|---|---|---|---|---|---|---|---|
| RF-037 | P0 | Crear orden de trabajo con proceso y tipo | Contiene objetivo, metas, fechas, responsable y tipo de gestión válido. | CASO | M5 / AC-06 | UX-23–28; ST-10,18,19 | N; D-04/D-05 |
| RF-038 | P0 | Reutilizar estados existentes de operación | Borrador, planificada, ejecución, revisión, finalizada/cancelada con transiciones. | BASE | M5 / AC-06 | UX-23–28; ST-10,18,19 | B; D-04/D-05 |
| RF-039 | P0 | Planificar tareas, responsable, modalidad y recursos | Registro no permite período incoherente ni asignación fuera del alcance. | FLUJO | M5 / AC-06 | UX-23–28; ST-10,18,19 | A; D-04/D-05 |
| RF-040 | P0 | Registrar solicitudes de autorización | Aprobación técnica y presupuestaria por actor con decisión fechada. | FLUJO | M5 / AC-06 | UX-27 (F) | N; D-04 |
| RF-041 | P0 | Impedir ejecución si falta autorización obligatoria | El backend rechaza transición aunque se manipule interfaz. | FLUJO | M5 / AC-06 | UX-27 (control backend) | N; D-04 |
| RF-042 | P0 | Devolver solicitud para corregir y reenviar | Se conserva historial de observaciones y versiones autorizadas. | FLUJO | M5 / AC-06 | UX-27 (F) | N; D-04 |
| RF-043 | P0 | Registrar tareas, avances, notas y evidencias | Se reutiliza el núcleo M4 anterior y acceso por responsable. | BASE | M5 / AC-06 | UX-26; anteriores 13–15 (R), ST-19 (P) | B; D-10 |
| RF-044 | P0 | Solicitar recepción/conformidad | Un rechazo lleva a corrección/reprogramación y no permite cierre final. | FLUJO | M5 / AC-06 | UX-28 (F) | A; D-07 |
| RF-045 | P0 | Validar cierre técnico y financiero | El cierre verifica tareas, evidencia, recursos, incidencias, costos y recepción según política. | FLUJO | M5 / AC-06 | UX-28,48 (F/P) | A; D-05/D-07 |
| RF-046 | P0 | Preservar trazabilidad ante reprogramación y cancelación | Historial mantiene antes/después, motivo y autor donde corresponde. | BASE | M5 / AC-06 | UX-24,26; anteriores 11,14 (R) | B; D-12 |
| RF-047 | P0 | Vincular trabajo a activo o solo a proceso/subárea | La orden permite ambos escenarios y valida coherencia de relaciones. | DIN | M5 / AC-06 | UX-23–28; ST-10,18,19 | A; D-04/D-05 |

### M6 — Mantenimientos

| ID | Prioridad | Requerimiento | Criterio de aceptación | Origen | Módulo / directriz | Diseño contextual (ver cobertura UX) | Código / decisión |
|---|---|---|---|---|---|---|---|
| RF-048 | P0 | Registrar plan preventivo por activo o alcance | Plan enlaza plantilla, frecuencia, responsable, requisitos y estado. | CASO | M6 / AC-07 | UX-29–32; ST-08,11,19 | N; D-07/D-08 |
| RF-049 | P0 | Generar programación preventiva | Una ocurrencia produce orden sin duplicación. | MATRIZ | M6 / AC-07 | UX-29–32; ST-08,11,19 | N; D-07/D-08 |
| RF-050 | P0 | Crear mantenimiento correctivo desde ticket | El ticket origen queda vinculado a la intervención. | CASO | M6 / AC-07 | UX-29–32; ST-08,11,19 | N; D-07/D-08 |
| RF-051 | P0 | Registrar intervención realizada | Se guarda diagnóstico, resultado, fechas, responsables, evidencia y costo. | CASO | M6 / AC-07 | UX-29–32; ST-08,11,19 | N; D-07/D-08 |
| RF-052 | P0 | Consultar mantenimiento pendiente, vencido y realizado | Filtros según activo, proceso y período retornan estado calculado. | CASO | M6 / AC-07 | UX-29–32; ST-08,11,19 | N; D-07/D-08 |
| RF-053 | P0 | Conservar historial cronológico de cada equipo | El detalle muestra intervenciones, fallas y gastos relevantes. | CASO | M6 / AC-07 | UX-29–32; ST-08,11,19 | N; D-07/D-08 |
| RF-054 | P1 | Guardar lecturas y duración de indisponibilidad | Datos utilizables en tendencias históricas, no predicción inventada. | CASO | M6 / AC-07 | UX-29–32; ST-08,11,19 | N; D-07/D-08 |
| RF-055 | P1 | Reprogramar plan o intervención con motivo | Reprogramación deja trazabilidad y no altera órdenes ya cerradas. | FLUJO | M6 / AC-07 | UX-29–32; ST-08,11,19 | N; D-07/D-08 |

### M7 — Tickets e incidencias

| ID | Prioridad | Requerimiento | Criterio de aceptación | Origen | Módulo / directriz | Diseño contextual (ver cobertura UX) | Código / decisión |
|---|---|---|---|---|---|---|---|
| RF-056 | P0 | Registrar ticket de falla o solicitud | Creado con solicitante, proceso, activo opcional, descripción y fecha. | CASO | M7 / AC-07 | UX-33–35,59; ST-12,21 | N; D-07 |
| RF-057 | P0 | Clasificar prioridad y estado del ticket | Triage y asignación con historial de responsables. | FLUJO | M7 / AC-07 | UX-33–35,59; ST-12,21 | N; D-07 |
| RF-058 | P0 | Asociar ticket a mantenimiento o proyecto | Relación conserva ticket de origen y seguimiento. | FLUJO | M7 / AC-07 | UX-33–35,59; ST-12,21 | N; D-07 |
| RF-059 | P0 | Registrar acciones de atención y evidencia | Adjuntos privados, notas, actor y línea de tiempo. | CASO | M7 / AC-07 | UX-33–35,59; ST-12,21 | N; D-07 |
| RF-060 | P0 | Resolver y cerrar con verificación | Cierre deja resolución, fecha y responsable; impedir cierre sin datos obligatorios. | FLUJO | M7 / AC-07 | UX-33–35,59; ST-12,21 | N; D-07 |
| RF-061 | P1 | Consultar tiempos de respuesta/resolución | Indicadores calculados desde marcas temporales registradas. | PROP | M7 / AC-07 | UX-33–35,59; ST-12,21 | N; D-07 |

### M8 — Proyectos y contratos

| ID | Prioridad | Requerimiento | Criterio de aceptación | Origen | Módulo / directriz | Diseño contextual (ver cobertura UX) | Código / decisión |
|---|---|---|---|---|---|---|---|
| RF-062 | P0 | Registrar proyecto con objetivo y alcance | Proyecto corresponde a proceso/subárea, activo opcional y orden central. | CASO | M8 / AC-08 | UX-36–41,54,55; ST-05,06,13 | N; D-06 |
| RF-063 | P0 | Registrar modalidad interna, externa o mixta | Modalidad controla qué datos y ejecutores se deben registrar. | CASO | M8 / AC-08 | UX-36–41,54,55; ST-05,06,13 | N; D-06 |
| RF-064 | P0 | Administrar catálogo de proveedores/contratistas | Alta, estado, contacto y documentación no sensible obligatoria. | CASO | M8 / AC-08 | UX-39 (F); ST-05 no sustituye empresas | N; D-06 |
| RF-065 | P0 | Registrar contratos y vigencias | Valor, plazos, partes, documentos y referencias a proyecto. | CASO | M8 / AC-08 | UX-40; ST-13 (P) | N; D-06 |
| RF-066 | P0 | Asignar hitos y entregables | Cada entregable tiene responsable, fecha y estado de conformidad. | CASO | M8 / AC-08 | UX-38; ST-13 (P) | N; D-06 |
| RF-067 | P0 | Distribuir trabajo mixto por responsable interno/externo | Hitos/actividades identifican ejecutor y contribución sin doble coste. | FLUJO | M8 / AC-08 | UX-36–41,54,55; ST-05,06,13 | N; D-06 |
| RF-068 | P0 | Vincular pagos contractuales a obligaciones | Pago y entrega corresponden a contrato y no se confunden con gasto. | CASO | M8 / AC-08 | UX-47 (F) | N (M10.4 local: pago contractual sobre gasto confirmado y resumen en el contrato, pendiente de validación); D-05/D-06 |
| RF-069 | P0 | Registrar recepción o no conformidad | Rechazo devuelve para corrección con evidencia. | FLUJO | M8 / AC-08 | UX-28,38 (F/P) | N; D-06/D-07 |
| RF-070 | P1 | Registrar garantías contractuales | Vigencia, cobertura y documentos consultables. | FLUJO | M8 / AC-08 | UX-36–41,54,55; ST-05,06,13 | N; D-06 |
| RF-071 | P1 | Comparar avance físico y financiero | Presentar porcentajes diferenciados; no promediar dinero y tareas. | FLUJO | M8 / AC-08 | UX-36–41,54,55; ST-05,06,13 | N; D-06 |

### M9 — Recursos y reservas

| ID | Prioridad | Requerimiento | Criterio de aceptación | Origen | Módulo / directriz | Diseño contextual (ver cobertura UX) | Código / decisión |
|---|---|---|---|---|---|---|---|
| RF-072 | P0 | Crear recursos individuales y por cantidad | Disponibilidad y estado se calculan desde datos reales. | BASE | M9 / AC-09 | UX-42–44; ST-14 | A (M9.1, pendiente de validación); D-12 |
| RF-073 | P0 | Validar conflictos y capacidad en transacción | Reservas simultáneas no superan capacidad y contiguas no chocan. | BASE | M9 / AC-09 | UX-42–44; ST-14 | A (M9.2, pendiente de validación; concurrencia real en Percona 8.4 pendiente, no certificado para producción); D-12 |
| RF-074 | P0 | Relacionar reserva a orden y opcionalmente actividad | Recurso no puede asociarse a trabajo de área no autorizada. | BASE | M9 / AC-09 | UX-42–44; ST-14 | A (M9.2, pendiente de validación); D-12 |
| RF-075 | P0 | Proteger entregas dentro de período | Una entrega anticipada se rechaza; cualquier ajuste de período se autoriza y revalida sin duplicar ocupación (D-12). | PROP | M9 / AC-09 | UX-42–44; ST-14 | A (M9.3, pendiente de validación: entrega con receptor y hora del servidor, devolución total/parcial, movimientos); D-12 |
| RF-076 | P0 | Bloquear mantenimiento con unidades reservadas/en uso | Exigir resolver compromisos previos; no borrar historial. | PROP | M9 / AC-09 | UX-42–44; ST-14 | A (M9.3, pendiente de validación); D-12 |
| RF-077 | P0 | Cancelar futuras reservas al cancelar actividad/orden | Impide cancelar si existe uso en curso sin liberación. | PROP | M9 / AC-09 | UX-42–44; ST-14 | A (M9.4, pendiente de validación: bloqueo atómico con entregas pendientes, cancelación de reservas no entregadas con referencia a la transición, idempotencia y avisos en la interfaz); D-12 |
| RF-078 | P1 | Registrar consumos de materiales si son aprobados | Alcance separado del recurso retornable; no asumir que existe. | PEND | M9 / AC-09 | UX-44; ST-19 alude a repuestos (P) | C; D-12 |

### M10 — Presupuestos, gastos y pagos

| ID | Prioridad | Requerimiento | Criterio de aceptación | Origen | Módulo / directriz | Diseño contextual (ver cobertura UX) | Código / decisión |
|---|---|---|---|---|---|---|---|
| RF-079 | P0 | Registrar presupuesto por orden/mantenimiento/proyecto | Importe y partidas vinculadas a trabajo, con aprobación. | CASO | M10 / AC-10 | UX-45–48; ST-15 | N (M10.1, pendiente de validación: un presupuesto por orden; mantenimientos y proyectos usan el de su orden); D-04/D-05 |
| RF-080 | P0 | Registrar costo estimado y presupuesto aprobado por separado | Se preserva versión estimada y monto autorizado. | FLUJO | M10 / AC-10 | UX-45–48; ST-15 | N (M10.1, pendiente de validación: estimado por versión inmutable; aprobado = última versión aprobada); D-04/D-05 |
| RF-081 | P0 | Registrar compromisos y contratos | Un monto comprometido no se asume gasto ni pago. | FLUJO | M10 / AC-10 | UX-45–48; ST-15 | N (M10.2, pendiente de validación: compromisos por orden limitados por la versión aprobada, opcionalmente sobre un contrato M8; sin gastos ni pagos); D-04/D-05 |
| RF-082 | P0 | Registrar gastos reales y comprobantes | Gasto con concepto, fecha, moneda, monto y trabajo; adjunto protegido. | CASO | M10 / AC-10 | UX-46 (F) | N (M10.3 local, pendiente de validación); D-05/D-10 |
| RF-083 | P0 | Registrar pagos parciales/totales | Pagos vinculados a obligación/gasto/contrato y sin doble conteo. | CASO | M10 / AC-10 | UX-47 (F) | N (M10.4 local, pendiente de validación; sin anticipos, reversión ni conciliación bancaria); D-05 |
| RF-084 | P0 | Comparar previsto vs real y calcular desviación | Total por trabajo/proceso/activo coincide con movimientos vigentes. | CASO | M10 / AC-10 | UX-45–48; ST-15 | N (M10.5 local: conciliación por orden y relaciones canónicas, pendiente de validación); D-04/D-05 |
| RF-085 | P0 | Solicitar autorización presupuestaria | Impedir ejecución cuando se requiera y no esté aprobada. | FLUJO | M10 / AC-10 | UX-27,45 (F/P) | N (M10.1, parcial: solicitud presupuestaria sobre el motor M5.3 y bloqueo del inicio si la orden tiene presupuesto; regla institucional de requerimiento y aprobadores económicos pendientes); D-04/D-05 |
| RF-086 | P0 | Registrar cierre financiero | Dejar costo final y obligaciones conciliadas según regla acordada. | FLUJO | M10 / AC-10 | UX-48 (P: conciliación y solicitud; falta decisión) | N (M10.5 parcial: confirmación bloqueada por falta de autoridad); D-04/D-05 |
| RF-087 | P0 | Aplicar moneda configurada para empresa | No fijar una divisa ni tasas de cambio inventadas. | PROP | M10 / AC-10 | UX-45–48; ST-15 | N; D-04/D-05 |

### M11 — Dashboard e informes

**Avance M11.1 (local):** UX-49 dispone de panel autenticado y filtrable por área/proceso autorizado. RF-088 cubre conteos operativos de estado actual; el filtro temporal está pendiente de definir para cada métrica. RF-090 distingue planes activos, ocurrencias vencidas y órdenes correctivas abiertas. RF-093 muestra reservas y recursos, sin interpretarlos como disponibilidad absoluta. RF-092 presenta estimado, autorizado, comprometido, gastado, pagado, pendiente y desviación agrupados por moneda con aritmética decimal exacta. RF-091 muestra cumplimiento uniforme de entregables en los cinco proyectos recientes, reutilizando la consulta M8.5; no representa avance físico ponderado. RF-089 sigue pendiente de metas institucionales. No se presenta cierre financiero confirmado. RF-094–096 y UX-50 pertenecen a fases posteriores.

**Avance M11.2 (local, pendiente de validación):**
- **RF-029 (cubierto parcialmente):** `/calendario` muestra fechas reales en vistas de mes, semana y agenda, en solo lectura y limitadas al alcance de cada cuenta.
  - **Incluye:** órdenes, actividades, tareas, ocurrencias preventivas y fechas previstas marcadas como tales, hitos, entregables, contratos, garantías y reservas.
  - **Excluye, por no tener fecha de vencimiento real:** tickets (sin SLA definido, D-03), solicitudes M10 y movimientos económicos.
  - **Pendiente:** la periodicidad por uso sigue dependiendo de D-08.
- **RF-101 (cubierto parcialmente):** avisos internos para eventos con destinatario determinable.
  - **Eventos cubiertos:** asignación y reasignación de actividades y tickets; solicitud y decisión de autorizaciones técnicas y presupuestarias; solicitud de recepción técnica; reservas registradas o canceladas para una actividad.
  - **No cubierto:** los avisos automáticos de vencimiento no están implementados (no hay scheduler autorizado). Los recordatorios de fechas son indicadores calculados al consultar.
  - **Pendiente de D-04/D-05/D-10:** destinatarios institucionales como jefes de área, escalamientos, avisos financieros a Administradores y cierre financiero.
- **UX-51:** centro de notificaciones con campana; la campana no sustituye la bandeja.

**Avance M11.3 (local, pendiente de validación):**
- **RF-094 (cubierto para el catálogo R1–R6):** `/reportes` ofrece vista previa paginada y descarga de PDF y XLSX reales generados con la misma definición de datos. Respeta los filtros, el alcance de la cuenta (`visiblePara`) y los permisos, que se reevalúan en cada descarga. Las descargas se auditan solo con metadatos y no hay archivos públicos, correo ni reportes programados.
  - **Catálogo:** R1 órdenes; R2 actividades; R3 mantenimiento; R4 tickets; R5 proyectos y entregables, y recursos y reservas; R6 situación económica. R6 solo está disponible con `presupuestos.consultar`, nunca para el Operador.
  - **Límites:** período de hasta 366 días; PDF hasta 500 registros; XLSX hasta 10 000 registros.
- **Fuentes de cada reporte:** R2 cubre el cumplimiento operativo (RF-088). R3 separa ocurrencias registradas, órdenes correctivas y fechas previstas calculadas, con las mismas fechas que el calendario M11.2 (RF-090). R5 muestra el cumplimiento uniforme de entregables, sin valores de contratos (RF-091, parte física). R6 coincide con M10.5/M11.1 por moneda, sin sumar monedas ni volver a contar pagos como gastos (RF-092). R5 de reservas lista reservas por solapamiento, sin calcular disponibilidad (RF-093).
- **Fuera de alcance:** RF-089 (metas institucionales) y RF-096 (indicadores históricos). Tampoco incluye el SLA de tickets (D-03), la periodicidad por uso (D-08) ni el cierre financiero confirmado (D-04/D-05). R6 muestra importes acumulados por orden a la fecha de generación; su período selecciona órdenes y no limita los movimientos. No existe un reporte de gastos o pagos por período de registro.

**M11.4 — RF-096 (tendencias implementadas localmente, validación en curso).** `/tendencias` presenta siete grupos: operaciones, actividades/tareas, tickets, mantenimiento, proyectos/entregables, reservas y movimientos económicos. Cada serie declara fuente, fecha, unidad y significado. Se distinguen hechos fechados, fechas programadas vigentes y clasificación por estado actual de registros de una cohorte. La pantalla no reconstruye el estado que existía en una fecha pasada. Los gráficos SVG tienen descripción y tabla accesible equivalente; filtros de área/proceso se resuelven en servidor con `visiblePara` en cada consulta. Agrupación semanal ISO, mensual y trimestral; por defecto últimos 12 meses, con límites de intervalos y comparación solo entre conteos de hechos comparables. Los intervalos sin hechos son cero; una fuente insuficiente aparece «No disponible».

En economía se muestran por fecha de registro presupuestos presentados y aprobados, compromisos activados, gastos confirmados y anulados, pagos registrados, conciliaciones y solicitudes de cierre. Los importes se suman con `Dinero` por moneda, sin convertir ni mezclar. Una anulación es un hecho separado, no ingreso. No se ofrecen saldos o desviaciones históricos sin fotografía verificable. R6 sigue siendo un reporte de acumulados actuales por orden, no una serie de gasto por fecha. Las reservas que comienzan o se solapan son planificación registrada de las actualmente no canceladas; sus entregas y devoluciones sí son movimientos históricos. Una ocurrencia preventiva programada no es trabajo ejecutado. RF-096 no constituye un motor predictivo ni cubre RF-089 (metas), D-03 (SLA), D-08 (uso) o la confirmación de RF-086 (D-04/D-05). La consulta de tendencias no crea notificaciones ni altera datos de M1–M10.

| ID | Prioridad | Requerimiento | Criterio de aceptación | Origen | Módulo / directriz | Diseño contextual (ver cobertura UX) | Código / decisión |
|---|---|---|---|---|---|---|---|
| RF-088 | P0 | Dashboard filtrado por rol, proceso y período | Conteos solo consideran registros autorizados. | CASO | M11 / AC-11 | UX-49,50; ST-16 | N; D-11 |
| RF-089 | P0 | Reportar metas y cumplimiento | Numerador/denominador y corte temporal documentados. | CASO | M11 / AC-11 | UX-49,50; ST-16 | N; D-11 |
| RF-090 | P0 | Mostrar mantenimientos realizados y vencidos | Lista se reconcilia con planes y ejecuciones. | CASO | M11 / AC-11 | UX-49,50; ST-16 | N; D-11 |
| RF-091 | P0 | Mostrar avance físico y financiero por proyecto | Separar indicadores de entregables y dinero. | CASO | M11 / AC-11 | UX-49,50; ST-16 | N; D-11 |
| RF-092 | P0 | Mostrar presupuesto frente a gasto real | No sumar pagos de nuevo como gastos. | CASO | M11 / AC-11 | UX-49,50; ST-16 | N; D-11 |
| RF-093 | P0 | Mostrar uso de recursos y reservas | Indicadores basados en ocupación y estados vigentes. | CASO | M11 / AC-11 | UX-49,50; ST-16 | N; D-11 |
| RF-094 | P0 | Exportar PDF y Excel autorizados | Exportación respeta filtros y alcance del usuario. | PROP | M11 / AC-11 | UX-50; anterior 23 (R), ST-16 botones | N; D-11 |
| RF-095 | P1 | Consultar historial por proceso/activo/trabajo | Presentar activos inactivos y operaciones cerradas cuando autorizado. | DIN | M11 / AC-11 | UX-15,32,50 (P/R) | N; D-02/D-11 |
| RF-096 | P1 | Incluir indicadores históricos para futuro predictivo | Tendencias sin atribuir capacidad predictiva automática. | CASO | M11 / AC-11 | UX-49; ST-16 (P) | N; D-11 |

### SRV — Transversales

| ID | Prioridad | Requerimiento | Criterio de aceptación | Origen | Módulo / directriz | Diseño contextual (ver cobertura UX) | Código / decisión |
|---|---|---|---|---|---|---|---|
| RF-097 | P0 | Registrar auditoría de acciones relevantes | Autor, fecha, entidad, transición y campos permitidos; nunca secretos. | BASE | SRV / AC-12 | UX-52; ST-17 (P) | B; D-10 |
| RF-098 | P0 | Almacenar evidencias privadas | Sin URL pública directa; validación de MIME, tamaño y permiso por objeto. | BASE | SRV / AC-12 | UX-26,60; anterior 15 (R) | B; D-10 |
| RF-099 | P0 | Conservar datos e historial al inactivar | No borrar trabajos/costos/referencias por cambios de catálogo. | DIN | SRV / AC-12 | UX-09,13,16 (control backend) | A; D-01/D-03 |
| RF-100 | P0 | Configurar tipos de gestión sin listas fijas | Alta de tipo compatible con motor de flujo aprobado, sin inventar pantallas dinámicas. | DIN | SRV / AC-12 | UX-62 (F); ST-01 acciones fijas | N; D-03 |
| RF-101 | P1 | Emitir notificaciones internas en eventos relevantes | Asignaciones, aprobaciones, vencimientos y devoluciones con destinatario autorizado. | PROP | SRV / AC-12 | UX-51; anterior 24 (R) | N; D-10 |
| RF-102 | P0 | Rechazar manipulación de IDs, estado y campos internos | Form Requests y Policies validan cada ruta, incluida descarga/exportación. | BASE | SRV / AC-12 | UX-01–62 (control transversal) | B; D-02 |
| RF-103 | P0 | Probar migraciones aditivas y conservación de datos | Pruebas aisladas comparan IDs, relaciones e historia; rollback aplicativo no elimina registros nuevos. | PROP | SRV / AC-12 | Sin pantalla: prueba de compatibilidad | N; — |

### Requisitos explicitados en la reconciliación

| ID | Prioridad | Requerimiento | Criterio de aceptación | Origen | Módulo / directriz | Diseño contextual (ver cobertura UX) | Código / decisión |
|---|---|---|---|---|---|---|---|
| RF-104 | P0 | Conservar recuperación, perfil y cambio seguro de contraseña | Token temporal Laravel, correo local log en demo, validación y perfil sin elevar permisos. | BASE | M1 / AC-01 | UX-02,03; anteriores 02,03 (R) | B; — |
| RF-105 | P0 | Separar empresa, persona externa y cuenta de acceso | Asignación contractual no exige ni crea cuenta; acceso externo solo por autorización y alcance explícitos. | CASO/PROP | M8 + M1 / AC-08 | UX-39,41,54,55; ST-05,06,13 (P/F) | N; D-06/D-02 |
| RF-106 | P2 | Operar offline solo si se aprueba su alcance | Cola, reintentos idempotentes, conflicto por versión, permisos revalidados y rechazo visible; sin envíos duplicados. | PEND (Stitch) | SRV + M5/M7 / EV-01 | UX-61 (F); ST-18–21 solo indicadores | C; D-09 |
| RF-107 | P1 | Gestionar expediente documental y versiones | Documento privado vinculado a entidad/versión, permisos por objeto, historial y vencimiento cuando corresponda. | PROP | SRV / AC-12 | UX-60 (F); archivos resumidos ST-08,13 | A; D-10 |
| RF-108 | P2 | Identificar activos mediante QR si se aprueba | TAG manual alternativo; código inválido/ajeno no revela datos; manejar cámara denegada. | PEND (Stitch) | M3 / AC-03, EV-01 | UX-58; ST-20 (P) | C; D-09 |

**Total: 108 RF**, manteniendo RF-001–103. Prioridad no equivale a aprobación de políticas pendientes ni implementación.

## 3. Requerimientos no funcionales

| ID | Atributo | Condición verificable propuesta | Estado de definición |
|---|---|---|---|
| RNF-01 | Compatibilidad | Laravel 12, PHP 8.4, Blade, Tailwind 4, Vite y SQLite existentes; Percona MySQL 8.4 objetivo documental. | Motor objetivo no verificado en esta revisión |
| RNF-02 | Autorización | Rutas, listados, detalles, descargas y exportaciones comparten controles por rol/área/proceso/asignación. | Obligatorio |
| RNF-03 | Contraseñas | Hash seguro, tokens temporales de un uso, recuperación sin revelar existencia de cuentas. | Existente |
| RNF-04 | Privacidad | Evidencias, contratos y facturas fuera de `public/`; descargas autorizadas, sin `APP_DEBUG` en producción. | Obligatorio |
| RNF-05 | Auditoría | Registrar actor, fecha UTC, entidad y transición sin secretos ni contenidos libres sensibles. | Obligatorio |
| RNF-06 | Integridad | Relaciones FK, restricciones de estado, invariantes y transacciones atómicas. | Obligatorio |
| RNF-07 | Concurrencia | Simular secuencialmente y probar paralelismo real sobre Percona aislado (reservas, generación de ocurrencias, autorizaciones). | Pendiente de verificar |
| RNF-08 | Rendimiento | Paginación, filtros indexados y consulta eficiente; medir objetivo de respuesta con volumen real antes de fijar SLA. | Propuesta |
| RNF-09 | Accesibilidad | Teclado, etiquetas, validación legible, contraste y diseño responsivo en flujos esenciales. | Obligatorio |
| RNF-10 | Disponibilidad | Despliegue con backups, restauración verificada, logs y monitoreo acordado. | Pendiente de producción |
| RNF-11 | Persistencia | Conservar disco privado y soporte de `SIGO_ARCHIVOS_PRIVADOS_RUTA`; persistencia entre releases se valida en fase autorizada. | Soporte existente; despliegue no verificado aquí |
| RNF-12 | Protección de datos | Mínimo privilegio, no almacenar credenciales en repositorio, ocultar información de terceros en vistas. | Obligatorio |
| RNF-13 | Internacionalización | Interfaz en español; horas UTC persistidas y zona de presentación configurada; fechas civiles sin desplazamiento accidental. | Propuesta |
| RNF-14 | Versionado | Migraciones aditivas; preservar `main`/producción y datos de M1–M4; Git en rama separada. | Obligatorio |
| RNF-15 | Pruebas | Suite PHPUnit sin regresiones, Pint, compilación Vite y pruebas de permisos negativos, integridad, importación y conservación durante migraciones. | Obligatorio |
| RNF-16 | Importación | Importación de catálogos valida relaciones, frecuencias ambiguas, duplicados y deja reporte de rechazados. | Propuesta |
| RNF-17 | Trazabilidad | Estados y reprogramaciones no borran historia; inactivación lógica por defecto de catálogos. | Obligatorio |
| RNF-18 | Documentación | Manual técnico, glosario, matriz RF → módulo/pantalla/prueba, modelo de datos y guía de demo. | Obligatorio |

## 4. Reglas de negocio transversales

| ID | Regla | Verificación |
|---|---|---|
| RN-01 | Área administrativa ≠ proceso técnico | Las tablas y filtros no mezclan pertenencia de usuario y clasificación técnica. |
| RN-02 | Subárea opcional | Se permite proceso sin subárea y orden/proyecto sin activo. |
| RN-03 | Sólo catálogos activos para altas | Historias pueden consultar inactivos; las nuevas operaciones los rechazan. |
| RN-04 | Plantilla ≠ instancia | Modificar frecuencia/criterio no reescribe trabajos anteriores. |
| RN-05 | Frecuencia estructurada | No generar calendario con textos ambiguos sin revisión. |
| RN-06 | Una ocurrencia programada, una orden | Clave única por plan y período/lectura de disparo. |
| RN-07 | Autorización independiente del estado | Rechazar ejecución sin aprobaciones requeridas, también mediante POST directo. |
| RN-08 | Cambiar alcance/costo autorizado puede requerir reaprobar | Política configurada y evento auditado. |
| RN-09 | Recepción no conforme | Devolver a corrección, preservar entregables y motivos. |
| RN-10 | Cierre técnico y financiero | Ambas validaciones se satisfacen, sin forzar pago completo si política no lo exige. |
| RN-11 | Preventivo y correctivo afectan historial del activo | Un correctivo puede originarse en ticket; referencia trazable. |
| RN-12 | Ejecución mixta | Asignar responsable interno/externo en actividad/hito; costos sin duplicación. |
| RN-13 | Pago ≠ gasto | Desviación y costo final se calculan desde gastos; pagos liquidan obligaciones. |
| RN-14 | Recursos con período [inicio,fin) | Contiguos no solapan; cantidad total no excede máximo simultáneo. |
| RN-15 | Evidencia de acceso restringido | El URL/ID conocido no concede descarga a un usuario sin permiso. |
| RN-16 | Auditoría no editable por interfaz | Se preserva actor, momento y cambio permitido. |

## 5. Casos de uso de demostración y verificación

| Caso | Actor principal | Secuencia / evidencia de aceptación |
|---|---|---|
| CU-01 | Administrador | Crea proceso nuevo, subárea opcional, tipo de activo, equipo y actividad; aparecen en selección sin deploy. |
| CU-02 | Supervisor | Selecciona proceso sin subárea ni activo y crea proyecto de mejora, con presupuesto. |
| CU-03 | Supervisor | Configura plan de inspección semanal, lo genera y comprueba que no duplica la orden. |
| CU-04 | Operador | Reporta falla; supervisor deriva ticket a correctivo; historial vincula ticket, equipo, reparación y costo. |
| CU-05 | Aprobador | Devuelve presupuesto por corrección; segunda versión queda aprobada y permite ejecutar. |
| CU-06 | Equipo mixto | Proyecto con tareas internas y externas, contrato, entregables, avance y pagos parciales. |
| CU-07 | Supervisor | Reserva equipo; conflicto concurrente se rechaza; cancelación libera compromiso conforme reglas. |
| CU-08 | Revisor | No conforme devuelve a corrección; conforme permite cierre técnico. |
| CU-09 | Responsable financiero | Registra gasto y dos pagos; el costo no aumenta por registrar el segundo pago. |
| CU-10 | Auditor | Consulta historial y exporta reporte autorizado, sin poder modificar ni ver activos fuera de su alcance configurado. |

## 6. Matriz de cobertura y situación real

| Bloque | Estado del código informado | Ajuste para el nuevo caso |
|---|---|---|
| M1 anterior | Completo y probado | Ampliar permiso de procesos, contratos, costos y autorizaciones. |
| M2 anterior | Completo y probado | Mantener `areas`, agregar procesos y subáreas. |
| M3 anterior | Completo y probado | Reusar `operaciones` como órdenes; nuevas relaciones y autorización. |
| M4 anterior | Completo y probado | Reusar `actividades`/`tareas`; catálogo, frecuencias y planes nuevos. |
| M5 anterior | Preliminar preservado en `ee80efc`; validación final pendiente | Revisar políticas, concurrencia, reservas y adaptación a órdenes. |
| Tickets, mantenimientos, proyectos, finanzas | Sin implementación confirmada en esta conversación | Nuevos módulos; no reportarlos como terminados. |
| Dashboard, PDF/XLSX, notificaciones y consulta de auditoría | Planificados | Deben diseñarse e implementarse, respetando permisos. |

## 7. Decisiones abiertas y criterios de salida

Las decisiones siguientes son la fuente única de pendientes. **El usuario confirmó D-01/D-02 únicamente para F1.1 durante su implementación.** Las ampliaciones restantes no están aprobadas por este documento. El asesor ratifica reglas de negocio; el usuario autoriza cada fase y, separadamente, cualquier actuación sobre datos/infraestructura. Los ejemplos monetarios y normativos de Stitch no constituyen decisiones.

| ID | Decisión a ratificar / propuesta revisable | RF afectados | Etapa que condiciona |
|---|---|---|---|
| D-01 | Confirmado para F1.1: un nivel de subárea y un área responsable opcional por proceso. Administrador administra; inactivar conserva relaciones/estados hijos y bloquea nuevas selecciones. No altera trabajo anterior ni pausa planes. Integración con trabajo abierto futuro pendiente. | RF-006–013, RF-099 | F1.1 confirmado; ampliaciones posteriores pendientes Inactivación de procesos, subáreas y áreas (SIGO 1.1) acordada en `docs/DECISIONES_D01_D02_D09.md`, pendiente de ratificación formal. |
| D-02 | Confirmado para F1.1: Administrador gestiona y asigna acceso; Supervisor, Operador y Auditor consultan solo procesos explícitamente asignados. Sin herencia por área/responsabilidad ni alcance global del Auditor. Permisos económicos, capacidades posteriores y cuentas externas pendientes. | RF-002,005,011,035,102,105 | F1.1 confirmado; ampliar por fase Alcance del Auditor en M9 (sin acceso global a recursos) acordado en `docs/DECISIONES_D06_D12.md` §3.3, pendiente de ratificación formal. Alcance común del Auditor en todos los módulos, órdenes sin proceso y designaciones excepcionales acordados en `docs/DECISIONES_D01_D02_D09.md`, pendiente de ratificación formal. |
| D-03 | Tipos/ficha mínima, aplicabilidad de plantillas, activo sin subárea, avería frente a baja, herencia y trabajo libre; tipos de gestión enlazados a flujos conocidos. | RF-014–025,030–037,047,100 | F1.2 confirmado: ficha mínima, activo sin subárea, avería ≠ baja, aplicabilidad tipo–proceso. F1.3 implementado, pendiente de validación: aplicabilidad de plantillas acumulativa (§12). F1.4 implementado, pendiente de validación: herencia de subárea desde el activo y trabajo libre por descripción no persistida (§13) Propuesta funcional SIGO 1.1 consolidada en `docs/DECISIONES_D03_D08.md`, pendiente de ratificación formal. |
| D-04 | Solicitantes, aprobadores, separación de funciones, límites monetarios y cambios que invalidan autorización; técnica y economía por versión. | RF-040–042,080,085 | F2: no habilitar aprobación económica con montos de maqueta. M5.3 implementado, pendiente de validación (arquitectura §16), con valores seguros por defecto: toda orden requiere autorización técnica; aprobador = Supervisor designado por el Administrador en el área, sin aprobar su propia solicitud, la orden que supervisa ni actividades a su cargo; el Administrador no aprueba; la huella de alcance propuesta invalida la autorización. Pendientes: órdenes exentas, aprobadores institucionales, excepciones a la separación, autorización presupuestaria y umbrales Propuesta funcional consolidada en `docs/DECISIONES_D04_D05_D07.md`, pendiente de ratificación formal. |
| D-05 | Moneda, compromisos pendientes/acumulados, impuestos/anticipos, anulaciones, pagos parciales, definición de disponible y cierre financiero (pagado, conciliado o no aplica justificado). | RF-045,068,079–087,092 | F2: presupuesto mínimo; F5: pagos y cierre Propuesta funcional consolidada en `docs/DECISIONES_D04_D05_D07.md`, pendiente de ratificación formal. |
| D-06 | Empresa/persona/cuenta, documentos externos mínimos, responsables de homologación, ejecución mixta por hito, contratos, garantías y relación proyecto–OT(s). Sin biometría ni salud por defecto. | RF-062–071,105 | F5: proyectos y externos; no bloquea catálogos F1 Propuesta funcional consolidada en `docs/DECISIONES_D06_D12.md`, pendiente de ratificación formal. |
| D-07 | Triage, derivaciones múltiples, SLA, verificación/reapertura de ticket, criterios de conformidad y revisores por tipo de trabajo. | RF-044–045,050–061,069 | F4 y recepción F2/F5 Propuesta funcional consolidada en `docs/DECISIONES_D04_D05_D07.md`, pendiente de ratificación formal. |
| D-08 | Frecuencias ambiguas, meses reales, OR/AND, uso/lecturas, vencimientos, cambios y recuperación de ocurrencias omitidas. No activar «por definir». | RF-019,023,026–029,048–055 | F1 solo almacena definición; generación en F4 Propuesta funcional SIGO 1.1 consolidada en `docs/DECISIONES_D03_D08.md`, pendiente de ratificación formal. |
| D-09 | Móvil online, QR y offline: dispositivos, datos locales, expiración, sincronización, conflictos, pérdida del dispositivo y retención. Offline no es condición de F1 ni obligación confirmada del caso. | RF-106,108 | F7 condicional; vistas móviles online pueden adelantarse Propuesta SIGO 1.1 (QR autenticado y movilidad en línea, sin modo sin conexión) consolidada en `docs/DECISIONES_D01_D02_D09.md`, pendiente de ratificación formal. |
| D-10 | Documentos permitidos, tamaño, clasificación, versiones, retención; destinatarios de avisos; privacidad de externos y auditoría. Audio/DWG y datos médicos no aprobados. | RF-059,065,082,097–098,101,107 | Por entrega que amplíe adjuntos/avisos; conservar evidencia actual Propuesta funcional SIGO 1.1 consolidada en `docs/DECISIONES_D10_D11.md`, pendiente de ratificación formal. |
| D-11 | KPI obligatorios, fórmulas/cortes, ponderación del avance, informes PDF/XLSX y permisos financieros; histórico sin predicción automática. | RF-071,088–096 | F6; no inventar OEE/MTBF ni certificaciones Propuesta funcional SIGO 1.1 consolidada en `docs/DECISIONES_D10_D11.md`, pendiente de ratificación formal. |
| D-12 | Reservas entre áreas/procesos, entrega anticipada, reprogramación, cancelación, uso vencido, kits/cuadrillas y consumibles. Preservar restricciones existentes mientras se revisa. | RF-020,039,046,072–078 | F3: revisión M9 preliminar Propuesta funcional consolidada en `docs/DECISIONES_D06_D12.md`, pendiente de ratificación formal. |

**Criterio de salida documental:** usuario revisa esta reconciliación y el alcance F1; el asesor ratifica D-01/02/03 en lo necesario para F1. Las demás decisiones se resuelven antes de su funcionalidad dependiente, sin bloquear trabajo independiente. Ninguna aprobación se presume por el paso del tiempo.

**Criterio de aceptación futura:** CU-01–10 con datos ficticios y pruebas de regresión/integridad; conservación del esquema/datos previos en copia aislada; concurrencia en motor objetivo antes de publicación. CU-11: las cuatro variantes de selección validan contexto sin crear órdenes en F1. CU-12 (condicional D-09): reintentar un envío offline no duplica ticket y un cambio ajeno produce conflicto visible. No se ejecutaron estos casos durante la documentación.

## 8. Glosario mínimo

- **Área:** dependencia administrativa / asignación y supervisión del personal.
- **Proceso:** línea de trabajo configurable, no necesariamente departamento.
- **Subárea:** clasificación opcional hija de un proceso.
- **Tipo de activo:** clase genérica (p.ej., Transformadores).
- **Activo:** equipo o instalación individual con historial.
- **Plantilla de actividad:** descripción reusable y frecuencia.
- **Actividad ejecutada:** trabajo concreto en una orden.
- **Orden de trabajo:** `operaciones` existente, enriquecida con proceso/tipo/contexto.
- **Ticket:** solicitud de atención, que puede generar correctivo o proyecto.
- **Plan preventivo:** calendario o disparador de futuras intervenciones.
- **Compromiso:** obligación contractual o reserva presupuestaria.
- **Gasto:** costo incurrido; **pago:** salida de fondos aplicada a obligación.
- **Cierre técnico/financiero:** dos validaciones diferentes antes de finalizar.

## 9. Fuentes y trazabilidad

Según la especificación heredada, `CASO` y `DIN` se atribuyen al DOCX; `CAT` del Excel genérico/dinámico; `MATRIZ` de la matriz académica; `FLUJO` del PDF de dos páginas y la hoja FLUJO DEL SISTEMA; `BASE` a los módulos previos y su documentación. Esta revisión contrastó código/documentos locales y las 21 maquetas; no volvió a abrir los originales académicos. La procedencia heredada se debe ratificar y no es una cita textual. `PROP` y `PEND` son decisiones de diseño, no instrucciones obligatorias del caso. **No fijar ejemplos de la fuente como catálogos únicos ni afirmar funciones de prototipo como implementadas.**

## 10. Evidencia de implementación F1.1

RF-006–013 se implementan en `/procesos` y las subáreas anidadas de su ficha. RF-010/012 incluyen scopes de selección de procesos/subáreas activos y exclusión por padre inactivo; no acreditan formularios de nuevas órdenes ni navegación dinámica. No se crean procesos para datos históricos.

| RF | Evidencia automatizada nueva |
|---|---|
| RF-006/011 | Área–proceso opcional sin mover usuarios; responsables explícitos; alcance independiente de área y roles globales anteriores |
| RF-007/008/009 | Altas/edición/estados, códigos normalizados y únicos; más de ocho procesos; cero o múltiples subáreas |
| RF-010/012/099 | IDs anidados ajenos rechazados; selecciones con padre activo; historial y estados propios conservados |
| RF-013 | Búsqueda, filtros, paginación y contadores dentro del alcance; subáreas limitadas al proceso |
| RF-005/097/102 | Roles permitidos/denegados, anónimos/inactivos, revocación, acciones directas, auditoría y rollback ante fallos |
| RF-103 | Ampliación/reversión solo en memoria; filas/columnas conservadas en usuarios, áreas, operaciones, actividades, tareas, recursos, reservas y auditoría |

Pruebas nuevas: `tests/Feature/Procesos/ProcesosSubareasTest.php` y `MigracionProcesosTest.php`; regresión con la suite existente. Los CU que requieren activos, catálogo, nuevas OT o finanzas no quedan satisfechos íntegramente por F1.1.

## 11. Evidencia de implementación F1.2 (nuevo M3)

RF-014–018 se implementan en `/tipos-activo` y `/activos`. D-03 queda confirmada en lo que define F1.2: ficha mínima genérica con campos técnicos opcionales, activo sin subárea, «averiado» distinto de baja administrativa y aplicabilidad tipo–proceso. Siguen pendientes de D-03 la aplicabilidad de plantillas (F1.3) y la herencia/trabajo libre del recorrido (F1.4). RF-019 (lecturas) y RF-020 (vínculo con recurso, analizado en arquitectura §11) no se implementan.

| RF | Evidencia automatizada nueva |
|---|---|
| RF-014 | CRUD de tipos, código único/permanente, activación/desactivación, aplicabilidad por proceso conservada al retirar y retiro rechazado con activos dependientes (también inactivos); solo Administrador |
| RF-015/016 | Activos con código único/permanente; proceso obligatorio, subárea opcional y del mismo proceso (también con IDs manipulados); cambio de proceso revalida tipo y subárea |
| RF-017 | Ficha con ubicación, datos técnicos opcionales, especificaciones, estado técnico y fecha no futura |
| RF-018/099 | Desactivar activo, tipo, proceso o subárea conserva filas y relaciones; inactivos excluidos de altas y de `seleccionablesPara`; averiado sigue seleccionable |
| RF-005/097/102 | Lectores solo ven procesos asignados (sin herencia por área ni responsabilidad), no modifican; anónimos/inactivos; auditoría sin textos libres y rollback ante fallo |
| RF-103 | Ampliación/reversión solo en memoria sin alterar tablas anteriores, incluidas las de F1.1 |

Pruebas nuevas: `tests/Feature/Activos/TiposActivoTest.php`, `ActivosTest.php` y `MigracionActivosTest.php`.

## 12. Evidencia de implementación F1.3 (catálogo M4), pendiente de validación

RF-021–026 se implementan en `/catalogo-actividades` como definición (sin generación). D-03 (aplicabilidad de plantillas) y D-08 (representación de frecuencias y OR/AND) se resuelven de forma propuesta en arquitectura §12, pendientes de ratificación; la herencia del recorrido y el trabajo libre siguen en F1.4, y vencimientos, lecturas y ocurrencias en M6.

| RF | Evidencia automatizada nueva |
|---|---|
| RF-021 | Aplicabilidad por proceso, subárea, tipo (respetando `proceso_tipo_activo`) y activo, configurable sin código; destinos ajenos, inactivos o manipulados rechazados; retiro/reactivación sobre la misma fila; resolución acumulativa sin duplicados y filtros dependientes |
| RF-022 | Descripción, objetivo, indicaciones, evidencia requerida y criterios estructurados por versión (1–30, sin repetidos, obligatorios u opcionales); no crean tareas |
| RF-023 | Periodicidad estructurada en columnas: bajo demanda, cada N días/semanas/meses/años, cada N horas; intervalos 0, negativos, decimales, textuales o excesivos rechazados |
| RF-024 | Reglas de proceso o subárea que no exigen activo; las cuatro combinaciones con/sin subárea y activo |
| RF-025 | Plantillas separadas de `actividades`; versiones inmutables, conflicto por versión base, edición sin cambios sin versión nueva; actividades ejecutadas inalteradas; desactivar conserva versiones y reglas |
| RF-026 | Sin valores textuales como «bimensual» o «por definir»; la combinada exige elegir «lo que ocurra primero» o «independientes», sin valor por defecto |
| RF-005/097/102/103 | Cuatro roles, cuentas inactivas, sin herencia por área o responsabilidad; auditoría sin textos libres y rollback; migración reversible en memoria sin alterar tablas anteriores |

Pruebas nuevas: `tests/Feature/Catalogo/PlantillasCatalogoTest.php`, `AplicabilidadCatalogoTest.php`, `AccesoCatalogoTest.php` y `MigracionCatalogoTest.php`.

## 13. Evidencia de implementación F1.4 (navegación), pendiente de validación

RF-030–033, 035 y 036 se implementan en `/despacho` (arquitectura §13). D-03 queda resuelta de forma propuesta en lo que define F1.4: herencia de la subárea desde el activo y trabajo libre mediante descripción no persistida. RF-034 queda parcial: el recorrido admite trabajar sin activo y sin plantilla, pero crear proyecto u orden depende de M5/M8.

| RF | Evidencia automatizada nueva |
|---|---|
| RF-030 | Tras iniciar sesión y desde `/` se redirige a `/despacho`; primera opción del menú para los cuatro roles |
| RF-031 | Variantes A–D; paso de subárea omitido sin subáreas activas; reinicio de pasos posteriores al cambiar; paso no alcanzado, campos de otro paso y sesión manipulada rechazados |
| RF-032 | Solo activos habilitados del proceso/subárea; averiado seleccionable; inactivos, de otra subárea o de procesos ajenos rechazados por POST |
| RF-033 | Plantillas de `ActividadesAplicables`: acumuladas por proceso, subárea, tipo y activo, una sola vez, sin inactivas ni reglas retiradas ni tipos retirados del proceso |
| RF-034 (parcial) | Trabajo sin activo y sin plantilla con descripción validada (5–500), escapada y no persistida |
| RF-035 | Acciones de consulta condicionadas por las mismas Policies que sus rutas (enlaces ofrecidos responden 200 para cada rol); futuras deshabilitadas «Próximamente» sin destino |
| RF-036 | Historial de cambios de activo y proceso para Administrador y Auditor; el historial técnico completo queda «Próximamente» (M5/M6) |

Prueba nueva: `tests/Feature/Despacho/DespachoTest.php`.


## M5.4 — Evidencia complementaria durante corrección autorizada

RF-043/044/097/098/102: una actividad completada admite archivos complementarios únicamente con la orden en ejecución, aprobación técnica vigente, actor responsable o gestor autorizado en alcance, sin recepción pendiente y con última transición explícita revisión → ejecución con motivo. No reabre la actividad ni modifica su alcance, catálogo o archivos históricos. Se registran actor, fecha y actividad, con las validaciones JPG/PNG/PDF y almacenamiento privado existentes.

RF-044: el reenvío evalúa las evidencias actuales y conserva decisiones previas. RF-045: una recepción conforme no habilita finalizar mientras M7/M10 no sean verificables. La política provisional D-07 requiere ratificación institucional, sin eliminar segregación de funciones.

Evidencia: `RecepcionOrdenesTest` cubre complemento autorizado, denegaciones, estados, archivos inválidos, conservación de datos/archivos, aprobación vigente, reenvío y cierre bloqueado. Playwright verificó el recorrido completo de devolución/complemento/conformidad y rechazo, escritorio 1440 px, móvil 390 px, teclado y validación de motivos en una base temporal. No se migró la base persistente.

## M6.4 — Mantenimiento correctivo manual (pendiente de validación)

RF-050 (parcial, sin M7): un Supervisor o Administrador con el área y el proceso a su cargo registra una necesidad correctiva con:
- falla reportada, fecha del reporte y autor de la sesión;
- proceso obligatorio, subárea y activo opcionales;
- supervisor, ejecutor, prioridad y fechas.

Se crea una orden M5 en borrador con una actividad de diagnóstico y reparación, sin plan ni autorización automática. En este flujo el origen queda como `manual` y `ordenes_correctivas.ticket_id` permanece nulo; M7.3 añade por separado la derivación explícita desde un ticket.

RF-051: la intervención de una orden correctiva es de tipo correctivo y exige la falla detectada, versionada con motivo, además del diagnóstico, el trabajo, el resultado, las fechas reales, el responsable y la indisponibilidad opcional. Las evidencias son privadas y se cargan en la actividad. El costo de RF-051 sigue pendiente de M10.

RF-052/053: el listado de operaciones filtra por origen y el historial del activo distingue preventivo, correctivo y orden general, con la falla, el diagnóstico, el resultado, los responsables, las evidencias y la recepción. Sin activo individual, el correctivo no aparece en ningún historial de activo.

RF-044/045: la recepción exige la intervención correctiva válida; la conformidad la decide un aprobador independiente y el cierre definitivo sigue bloqueado por M7/M10.

Quedan pendientes la evidencia obligatoria propia del correctivo, el reporte por Operador antes de M7, el efecto sobre el estado técnico y las prioridades por criticidad (arquitectura §20).

Evidencia: `tests/Feature/Mantenimiento/CorrectivosTest.php` y la prueba de migración M6.4 en `MigracionesM6Test`. La base persistente no se migró.

## M7.1 — Tickets: registro, clasificación y asignación

RF-056: implementado en M7.1 para falla o solicitud, con código único, proceso obligatorio, subárea y activo opcionales, solicitante y fecha del servidor. No se crea OT. El reporte no admite prioridad definitiva del solicitante; queda pendiente hasta el triage. UX-34 se implementa online, con validación de servidor y sin adjuntos ni funcionalidad offline.
F1.4 ofrece un enlace «Reportar ticket» con contexto revalidado para quien tiene permiso; la bandeja también permite abrir el formulario.

RF-057: implementado parcialmente en M7.1: Supervisor autorizado o Administrador clasifica tipo y prioridad; luego asigna un Operador activo del proceso y área. Hay historial de asignaciones y motivo de reasignación, control de versión contra doble decisión y auditoría sin textos libres. UX-33 ofrece bandeja, filtros y paginación; UX-35 ofrece detalle y controles de triage. Gravedad técnica y reglas de prioridad institucional quedan pendientes de D-07. La matriz de permisos es provisional: Administrador gestiona, Supervisor gestiona solo en área y proceso autorizados, Operador reporta y ve propios/asignados, Auditor solo consulta procesos asignados. El acceso explícito al proceso es obligatorio para los tres roles no administradores.

Al cierre de M7.1, RF-058–061 seguían pendientes: no había derivación a correctivo/proyecto, atención, evidencias del ticket, resolución, verificación ni indicadores de respuesta. M7.2 cubre atención y evidencias según se detalla abajo. M7.1 no reemplaza `ControlIncidenciasOrden`; el cierre de M5 permanece bloqueado como no verificable hasta M7.4. La base SQLite persistente y Oracle no se migraron durante M7.1.

## M7.2 — Atención, notas y evidencias del ticket

RF-059 queda implementado en su alcance M7.2: transición controlada de `asignado` a `en_atencion`, actuaciones del Operador responsable, observaciones del Supervisor/Administrador autorizado, historial de cambios y adjuntos privados JPG/PNG/PDF hasta 10 MB. El seguimiento y sus archivos conservan actor, fecha y vínculo al ticket; la descarga comprueba Policy e IDs relacionados. Un envío repetido no duplica la actuación y una versión obsoleta exige recargar. El reporte original y las asignaciones históricas de RF-056/057 se mantienen.

Regla provisional D-07: el solicitante sin asignación no registra actuaciones; el Auditor solo lee; un Supervisor o Administrador observa pero no firma trabajo técnico. Reasignar durante la atención devuelve el ticket a `asignado` para que el nuevo responsable lo inicie. D-10 mantiene pendientes formatos adicionales, retención y reglas documentales institucionales. RF-058 queda parcial con M7.3; RF-060 y RF-061 siguen pendientes. M7.2 no modifica `ControlIncidenciasOrden`; el cierre definitivo de M5 continúa bloqueado.

## M7.3 — Ticket de falla a mantenimiento correctivo

RF-050 y RF-058 quedan implementados para la derivación **a correctivo**: un Supervisor del área y proceso autorizados, o Administrador con permisos expresos, genera una orden M5 en borrador desde un ticket de falla clasificado y asignado. Se conserva el reporte original, la prioridad confirmada y el solicitante; el responsable vigente del ticket pasa a ser ejecutor inicial de la actividad. El actor y fecha de derivación constan en seguimiento y auditoría. Una clave foránea y una restricción única garantizan a lo sumo un correctivo por ticket; transacción y versión evitan órdenes huérfanas y decisiones obsoletas. Las solicitudes no derivan sin reclasificación autorizada.

Quedan pendientes la derivación a proyectos M8, la resolución y verificación M7.4, los indicadores RF-061 y la decisión D-07 sobre derivaciones múltiples y reglas institucionales. La orden sigue planificación, autorización técnica, ejecución y recepción M5/M6; crearla no resuelve el ticket ni habilita el cierre definitivo M5. El contrato de incidencias continúa no verificable hasta M7.4.

## M7.4 — Resolución, verificación y cierre de tickets (pendiente de validación)

RF-060, implementado:
- El Operador responsable propone la resolución con el ticket en atención. Registra la solución, el resultado, observaciones opcionales, las evidencias citadas del mismo ticket, el autor y la fecha del servidor. Una propuesta vacía se rechaza.
- La propuesta pasa el ticket a `pendiente_verificacion` y no lo aprueba.
- La verifica un aprobador designado del área del proceso, independiente: no puede ser quien propuso, el responsable del ticket ni el supervisor, un ejecutor o el responsable de la intervención de la orden vinculada.
- Si la verificación es **conforme**, el ticket se cierra con `cerrado_at` y conserva la resolución, el ejecutor, el verificador y las fechas.
- Si es **devuelta**, exige motivo y vuelve a atención. Cada nueva propuesta exige una nueva verificación.
- Las decisiones son inmutables.
- No hay cierre por cambio directo de estado. La reapertura (verificador, con motivo) solo procede si la verificación perdió vigencia, y conserva el cierre anterior.

RF-058/RF-050, tickets derivados a un correctivo:
- la conformidad del ticket exige la recepción técnica conforme y vigente de la orden M5; no exige la orden finalizada, porque sería circular;
- una orden cancelada, una recepción devuelta o una recepción que perdió vigencia impiden la conformidad o invalidan el cierre, lo que se informa en la ficha.

RF-045 (control de incidencias del cierre M5):
- `IncidenciasDeOrden` evalúa la relación explícita `ordenes_correctivas.ticket_id`.
- El resultado es *cumplido* con el ticket cerrado y su verificación vigente, o en un correctivo manual sin ticket.
- Es *bloqueado* con el ticket sin resolver, devuelto, en verificación o con su cierre invalidado.
- Es *no verificable* en órdenes sin relación de tickets modelada, con vínculos incoherentes o si la consulta falla.

Con M7 cumplido, la finalización sigue bloqueada: `VerificarCierreOperacion` y la interfaz exigen también el control M10, que permanece no verificable.

RF-061, implementado en la ficha: tiempos en minutos hasta la primera atención, la resolución verificada y el cierre verificado, calculados solo con marcas reales del servidor; además, la primera propuesta, las devoluciones, las reaperturas y si el ticket está abierto o cerrado. No hay SLA, metas ni tablero M11.

Quedan pendientes (D-07):
- quién verifica institucionalmente y si confirma el solicitante;
- la política definitiva de reapertura;
- la relación de tickets con órdenes generales, preventivas y proyectos (M8);
- SLA y metas.

Evidencia: `tests/Feature/Tickets/ResolucionM74Test.php` y `MigracionResolucionM74Test.php`; se ajustaron tres pruebas de M5 por el bloqueo explícito de M10. La base persistente no se migró.

## M8.1 — Proyectos: registro, alcance y modalidad (pendiente de validación)

RF-062, implementado: el proyecto se registra con nombre, objetivo y alcance sobre una orden central M5 obligatoria (relación 1:1 en la base).
- Proceso obligatorio; subárea y activo opcionales, revalidados en servidor.
- La orden se crea en borrador en la misma transacción; un doble envío no duplica nada.
- Coordinador interno opcional.
- Código `PRY-AAAA-NNNNN` único e inmutable.
- Edición solo con la orden en borrador, con control de versión (los formularios obsoletos se rechazan), motivo obligatorio al cambiar alcance o modalidad e historial de versiones inmutable.
- Nombre, objetivo, área, proceso, subárea, activo y fechas de la orden central se modifican solo desde la edición del proyecto en borrador. El formulario genérico de órdenes los rechaza en el servidor en cualquier estado y para cualquier rol, Administrador incluido; tras planificar, tampoco se reprograma hasta definir la reautorización (D-06). El contexto queda fijo desde el registro.
- El coordinador se revalida en cada edición; uno desactivado, sin acceso o de otra área hace fallar la edición entera, sin sustituto automático.

RF-063, implementado: modalidad interna, externa o mixta como declaración inicial.
- Externa y mixta pueden quedar en borrador sin contratistas.
- La orden central no inicia la ejecución mientras falte acreditación documental contractual (M8.2) o sigan no verificables los ejecutores externos (M8.3).
- La interna exige actividades con responsable institucional en la orden.

UX-36/UX-37, implementados: bandeja con filtros por proceso, modalidad, estado y texto, y paginación; formulario de alta con contexto dinámico y precarga desde el despacho; ficha y edición. No se muestran cifras de avance físico ni financiero.

Permisos provisionales: Administrador y Supervisor (áreas a cargo) registran y editan; el Operador consulta solo los proyectos que coordina; el Auditor consulta todo con historial. Ver la orden no da acceso al proyecto, ni a la inversa. *(C-02: el alcance global del Auditor es comportamiento provisional del código y contradice D-02; el alcance funcional acordado es exclusivamente por procesos asignados, ver `DECISIONES_D01_D02_D09.md` §2.2.)*

Sin cambios en M7/M10: la orden de proyecto deja el control de incidencias no verificable, explicando que aún no hay relación verificable entre proyectos y tickets (M8.5), y `FinanzasNoDisponibles` mantiene bloqueado el cierre definitivo.

Pendientes para M8.3–M8.5 y D-06:
- hitos, asignaciones, conformidad, garantías y avance;
- ratificar permisos, fechas previstas distintas del período de la orden, varias órdenes por proyecto y reautorización de alcance.

Evidencia: `tests/Feature/Proyectos/ProyectosM81Test.php` y `MigracionProyectosM81Test.php`. Se ajustó una prueba del despacho porque «Crear proyecto» dejó de ser una acción futura para el Operador. La base persistente no se migró.

### M8.2 implementado — RF-064, RF-065, UX-39 y UX-40

- RF-064: catálogo de proveedores con código único, razón social normalizada para coincidencias exactas, contacto comercial, identificador registral opcional, estado activo/inactivo, versiones y auditoría. La desactivación no borra contratos y excluye al proveedor de contratos nuevos.
- RF-065: contrato explícito de proyecto externo o mixto, con referencia única por proyecto, varias partes externas mediante `contrato_partes`, valor decimal, moneda ISO, fechas, estado administrativo, historial y documentos privados. No crea presupuesto, gasto, pago ni otra orden.
- UX-39: listado con búsqueda, filtro, paginación, alta, edición, desactivación y ficha histórica. UX-40: listado de contratos con filtros, ficha, partes, documentos, vigencia calculada y vínculo al proyecto.
- La formalización requiere un acto de registro expreso y documento contractual de la versión actual; no constituye aprobación jurídica o financiera. Una edición vuelve a borrador y exige una nueva acreditación sin destruir archivos ni versiones anteriores.
- `ControlPreparacionProyecto`: contrato vigente, documentado y con partes activas acredita solo el requisito **contractual**. Ejecutores externos M8.3 siguen no verificables y bloquean ejecución externa/mixta. Autorización M5, incidencias M7 y bloqueo financiero M10 permanecen.
- Matriz provisional D-06: Administrador gestiona proveedores; Supervisor y Auditor los consultan; Operador no accede. Administrador y Supervisor gestionan contratos solo en proyectos que pueden editar mientras la orden está en borrador; Auditor consulta los de su alcance y descarga documentos autorizados; Operador no accede por defecto. No hay facultad automática de aprobación jurídica o económica.
- Pendiente de ratificación: autoridad de formalización/homologación, documentos exigibles, excepciones de contratación en proyectos internos, cantidad de contratos requerida, monedas, modificación contractual tras planificación, ejecutores M8.3, garantías M8.4 y obligaciones M10. Percona exige prueba real de concurrencia antes de despliegue.

### M8.3 implementado — RF-066, RF-067, UX-38 y UX-41 (pendiente de validación)

- RF-066: hitos con código y secuencia por proyecto, resultado esperado, fechas dentro del período de la orden, orden de presentación, versión e historial. Entregables por hito con resultado verificable, criterio de aceptación, fecha comprometida dentro del hito y responsable de ejecución mediante asignaciones. El estado de conformidad queda para M8.4: ningún entregable se declara aceptado en esta fase.
- RF-067: asignaciones explícitas por entregable. Interna: usuario activo con alcance en el proceso y el área. Externa: proveedor activo, parte de un contrato del mismo proyecto no terminado ni cancelado, con vigencia que cubre la participación. Nunca se mezclan, ni se guarda el ejecutor como texto libre. En los proyectos mixtos, cada entregable declara la parte que lo ejecuta; no se duplican actividades ni costos.
- Preparación en tres grupos: operativa (hitos con entregables), contractual (contratos asignados acreditados) y de ejecutores (internos y externos válidos hoy). Estados cumplido, bloqueado y no verificable; un proyecto sin hitos o sin entregables de una parte nunca queda preparado. La modalidad interna reutiliza los responsables de M5 mediante la actividad vinculada. Cumplir M8 no autoriza el inicio: M5 sigue exigiendo la autorización técnica; M7 y M10 no cambian.
- Edición solo con la orden central en borrador, con versión, motivo en los retiros e historial inmutable; después de planificar, nadie cambia el cronograma ni los responsables, Administrador incluido. La ficha del proyecto rechaza períodos o modalidades incompatibles con el cronograma.
- Permisos provisionales: Administrador y Supervisor (sus áreas) planifican; Operador consulta los proyectos que coordina o en los que tiene una asignación interna; Auditor consulta e historial. Ver el proyecto no da acceso a contratos ni a documentos privados.
- UX-38/UX-41: cronograma en la ficha del proyecto con alertas de planificación incompleta, ficha de hito con entregables, criterios y ejecutores, y formularios de hito, entregable y asignación con selectores dependientes del proyecto y de la modalidad.
- Pendiente de ratificación (D-06): tipos de entregable por modalidad, asignación a contratos en borrador, fechas de participación obligatorias, alcance de consulta del Operador asignado, reautorización tras planificar y personas externas individuales. Dependencias con M8.4, M8.5 y M10.

Evidencia: `tests/Feature/Proyectos/CronogramaM83Test.php` y `MigracionCronogramaM83Test.php`. Dos pruebas de M8.1 se ajustaron porque la modalidad interna ya no se acredita solo con una actividad M5 con responsable, sino con trabajo identificable. La base persistente no se migró.

### M8.4 implementado — RF-069 y RF-070 (pendiente de validación)

- RF-069: estado de recepción por entregable (pendiente, presentado, devuelto, conforme), derivado de presentaciones y decisiones y separado del estado de planificación M8.3. No existe salto de planificado a conforme: solo una verificación registrada produce conformidad. Se presenta con la orden central en ejecución y la autorización técnica vigente; cada presentación exige resultado y de 1 a 5 evidencias privadas, y conserva versión del entregable, huella del criterio de aceptación, fecha del servidor, registrador y condiciones comprobadas.
- Interno: presenta el propio ejecutor apto (asignación activa o responsable de la actividad M5 vinculada). Externo: un Supervisor que gestiona la orden, el Administrador con gestión de proyectos o el coordinador apto registra la entrega indicando asignación (proveedor y contrato) y personal declarado del proveedor. Se guardan por separado quién hizo el trabajo y quién lo registró; no se crean usuarios ni sesiones del proveedor.
- Verificación independiente: conforme exige resultado verificado; devuelta exige motivo y aspectos a corregir. Decide solo el revisor designado de M5 (aprobador activo del área, Supervisor con proceso asignado, distinto del supervisor de la orden y de los responsables de actividades) que tampoco coordina el proyecto ni participó en el entregable (asignado, responsable de su actividad, registrador o ejecutor de cualquiera de sus presentaciones). El Administrador no tiene excepción.
- Corrección: una devolución habilita una presentación nueva con evidencia nueva; la anterior, sus archivos y su decisión se conservan. Una decisión por presentación, inmutable, sobre la última presentación; un entregable conforme no se reabre.
- Vigencia: las condiciones de ejecutor, asignación y contrato se evalúan al presentar y al verificar, y se guardan como instantánea. Un cambio posterior (contrato terminado, proveedor inactivo) no borra ni revierte una conformidad registrada. Una conformidad cuenta solo si coincide con la versión y el criterio vigentes del entregable.
- Integración M5: el requisito `entregables_proyecto` de `RequisitosOrden::ejecucion()` queda cumplido solo con todos los entregables vigentes conformes; pendiente si hay pendientes, presentados o devueltos (con sus códigos); no verificable sin hitos o con hitos sin entregables. Bloquea la solicitud de recepción técnica y la decisión conforme global, que lo revalida en servidor. Ninguna conformidad crea o decide una recepción M5, finaliza la orden ni levanta M7 o `FinanzasNoDisponibles`. M5 consulta la interfaz `ControlConformidadEntregables`, sin depender de clases concretas de M8.
- RF-070: garantías contractuales con tipo libre, cobertura, condiciones opcionales y fechas de inicio y vencimiento documentadas (no se infieren), sobre contratos formalizados o terminados. La vigencia (por iniciar, vigente, vencida) se calcula con la fecha civil de Tegucigalpa. Los cambios publican una versión nueva con motivo; los documentos privados quedan ligados a la versión vigente. No se exige garantía por contrato ni se inventan tipos o porcentajes. Desactivar al proveedor conserva la garantía. No se registran pagos, retenciones, gastos ni presupuestos.
- Permisos provisionales: Administrador gestiona garantías dentro de su alcance, sin conformidad automática ni autoverificación; Supervisor registra entregas externas y garantías en sus áreas y verifica si está designado; Operador presenta sus entregables internos y consulta lo asignado, sin garantías; Auditor solo consulta expedientes, historial y documentos.
- Pendiente institucional: autoridades de presentación externa y verificación, revisión excepcional de una conformidad, efecto de cambios contractuales posteriores, obligatoriedad y tipos de garantías, inicio legal y valor probatorio de documentos; cambio de estado contractual durante la ejecución (hoy M8.2 solo lo permite con la orden en borrador). Pendientes técnicos: restricciones y concurrencia real en Percona 8.4 aislado; M8.5 y M10.

Evidencia: `tests/Feature/Proyectos/RecepcionGarantiasM84Test.php` y `MigracionM84Test.php`. La base persistente no se migró.

### M8.5 — RF-058 y RF-071 (pendiente de validación)

- RF-058: `vinculos_ticket_proyecto` asocia un ticket existente con un proyecto y su única orden central. Una clave única nullable (`ticket_activo_id`) permite una sola asociación vigente y conserva las filas retiradas; el token único descarta reenvíos. Solo un ticket clasificado y asignado, con responsable activo, puede vincularse. Proceso, subárea y activo deben coincidir exactamente; el proyecto no puede estar cancelado o finalizado. Una derivación activa a correctivo excluye una asociación a proyecto, y viceversa. Rectificar o desvincular exige motivo; ninguna acción altera el reporte original ni cierra el ticket.
- M7/M5: la resolución de un ticket vinculado a proyecto exige recepción técnica global conforme y vigente de la orden central antes de la verificación independiente. La verificación guarda la recepción y su huella; su pérdida de vigencia bloquea otra vez M7. `IncidenciasDeOrden` consulta todas las asociaciones activas del proyecto, devuelve cumplido solo tras consulta completa sin pendientes (incluido el caso sin vínculos), bloqueado si hay tickets abiertos y no verificable si falta el esquema o una relación es inconsistente. No infiere tickets de otros proyectos del mismo proceso. M10 mantiene bloqueada la finalización.
- RF-071: `IndicadoresEntregablesProyecto` cuenta solo entregables planificados de hitos planificados. `conformes / total × 100`, con el mismo peso por entregable; el denominador vacío produce `null` y «No disponible». Se excluyen retiros, presentaciones sin decisión, devoluciones y conformidades de versión o criterio anterior. Por hito se muestran los mismos conteos y la situación temporal derivada de fechas reales. El indicador no mide obra ponderada. `IndicadoresFinancierosProyecto` devuelve `null` mientras M10 no ofrezca presupuesto, gasto y pago; el valor contractual se presenta únicamente como dato documental autorizado.
- UX-36/37/35: bandeja y ficha muestran cumplimiento, cronograma, incidencias visibles, orden, contratos autorizados y bloqueo financiero. La asociación se inicia desde la ficha del ticket; cada enlace requiere permiso sobre su propio objeto. Conteos visibles de tickets no revelan expedientes ajenos. No se muestran documentos privados por heredar acceso al proyecto.
- M8.5: la bandeja muestra por proyecto la preparación real de su modalidad (Cumplido, Bloqueado o No verificable) con los requisitos faltantes, calculada con el mismo algoritmo que la ficha sobre la página filtrada y dentro del alcance del usuario. Sin datos no hay preparación cumplida ni porcentajes inventados; cumplirla no autoriza la ejecución M5.
- Política provisional: Administrador y Supervisor con gestión del ticket y permiso de crear proyectos pueden asociar dentro de su alcance; Operador y Auditor solo consultan lo autorizado. Requiere ratificación institucional la cardinalidad de varias relaciones históricas, el criterio exacto para admitir tickets de alcance más amplio y la evidencia de proyecto que acredita cada clase de incidencia. Por seguridad se exige coincidencia exacta de alcance y recepción M5 vigente. Pendiente: concurrencia y restricciones reales en Percona 8.4 aislado, avance físico ponderado y finanzas M10.

Evidencia inicial: `tests/Feature/Proyectos/SeguimientoM85Test.php`. Las pruebas y el navegador usan bases temporales; no se migra la SQLite persistente.

### M9.1 — RF-072 y RF-020 (pendiente de validación)

- RF-072: recursos individuales (capacidad 1) y por cantidad (capacidad entera positiva con unidad física, nunca monetaria) en la tabla existente `recursos`, ampliada de forma aditiva. Código institucional único y permanente; nombre, categoría, modalidad, capacidad, unidad, área custodio, proceso/subárea/activo opcionales, estado administrativo, observaciones, creador, versión e inactivación con motivo. Las reglas se aplican en las acciones (también ante llamadas directas) y en la base (CHECK/disparadores y claves compuestas).
- La disponibilidad se calcula con las reservas reales del módulo preliminar; el catálogo distingue capacidad total y disponibilidad, y la ocupación no es un estado. No se generan reservas de ejemplo; la ficha declara «Reservas: pendiente de M9.2».
- RF-020: un recurso individual puede representar como máximo un activo M3 del mismo proceso (y su subárea); la ficha técnica sigue en M3.
- UX-42–44: catálogo con búsqueda, filtros (categoría, modalidad, estado, área, proceso, período), paginación, estados vacíos y acciones autorizadas; formulario con selectores dinámicos filtrados por permisos, errores en español junto al campo, versión y envío único; ficha con identificación, capacidad, contexto, activo, inactivación, historial e integraciones pendientes.
- Permisos: Administrador global; Supervisor en áreas a cargo y procesos asignados; Operador solo lectura de recursos vinculados a sus actividades; Auditor solo lectura global. RF-073–077 conservan el comportamiento preliminar, sin cambios; RF-078 no se implementa. *(C-02: la lectura global del Auditor es comportamiento provisional del código y contradice D-02; el alcance funcional acordado es exclusivamente por procesos asignados, ver `DECISIONES_D06_D12.md` §3.3 y `DECISIONES_D01_D02_D09.md` §2.2.)*
- Pendiente: ratificar proceso dentro del área custodio, efecto del estado técnico M3, reactivación, formato de código y D-12; validar restricciones y concurrencia en Percona 8.4 aislado.

- Revisión con reservas heredadas: modificaciones estructurales, salida de servicio e inactivación se bloquean con compromisos vigentes; la capacidad no baja de la ocupación comprometida; ninguna reserva se cancela o libera sola. Un activo M3 inhabilitado o no operativo impide reservas nuevas y entregas del recurso que lo representa (cancelar y liberar siguen permitidos) y un activo representado no cambia de proceso ni de subárea. RF-076 sigue pendiente de desarrollo funcional integral (M9.3). La custodia del área no implica exclusividad de uso; préstamos entre áreas pendientes de D-12.
Evidencia: `tests/Feature/Recursos/CatalogoRecursosM91Test.php`, `ReservasHeredadasM91Test.php`, `tests/Feature/MigracionRecursosM91Test.php` y ajustes mínimos en `CatalogoRecursosTest.php` y `Activos/ActivosTest.php`. Las pruebas y el navegador usan bases temporales; no se migra la SQLite persistente.

### M9.2 — Motor de reservas, disponibilidad y concurrencia

**RF-073 (implementado localmente; concurrencia real pendiente).** Sobre `reservas_recursos` y el motor heredado: transacción con orden fijo de bloqueos operación → actividad → activo M3 → recurso → reservas, revalidación del vínculo con el activo, lectura bloqueante de reservas vigentes y máximo simultáneo por eventos en `[inicio, fin)`. Individual: una ocupación por instante; por cantidad: nunca se supera la capacidad en ningún instante. Formularios con token UUID único (idempotencia por actor y contenido) y versión del recurso. SQLite temporal acredita reglas, integridad y migración; la prueba con conexiones paralelas en Percona 8.4 aislado está pendiente (entorno no disponible sin autorización), por lo que RF-073 **no está certificado para producción**.

**RF-074 (implementado).** Reserva asociada a una orden M5 del área custodio y con proceso al alcance del actor, actividad opcional de la misma orden, estado de orden admitido y período dentro de la planificación de la orden y de la actividad. Reservar no autoriza ni inicia la orden.

**Disponibilidad por período (implementada, orientativa).** Ficha y catálogo filtrado por período: capacidad, máxima ocupación simultánea, disponible en todo el período, estado administrativo, restricción técnica M3 y motivo; «No verificable» ante datos incoherentes. La acción recalcula bajo bloqueo al guardar.

**Preparados, sin desarrollo integral:** RF-075 (entrega dentro del período, con autorización M5 y activo operativo; devolución completa en M9.3), RF-076 (bloqueo conservador de mantenimiento con compromisos; flujo en M9.3), RF-077 (la cancelación de órdenes y actividades cancela reservas pendientes y exige liberar lo entregado). RF-078 sigue fuera de alcance.

Reservas vencidas: una entrega vencida sigue ocupando hasta su liberación formal; un período terminado sin entrega no libera ni cancela nada por sí solo y debe resolverse con una transición registrada. Decisiones pendientes: D-12 (préstamos entre áreas), facultad de reservar del Operador, política de uso vencido, reprogramación y mantenimiento de recursos comprometidos.

Evidencia: `tests/Feature/Recursos/MotorReservasM92Test.php`, `ReservasRecursosTest.php`, `IntegracionReservasOperacionesTest.php`, `OcupacionRecursoTest.php`, `ReservasHeredadasM91Test.php`; migración `2027_07_02_000001_idempotencia_reservas_m92.php`.

### M9.3 — Entrega, devolución, liberación y mantenimiento de recursos

**RF-075 (implementado localmente, pendiente de validación).** Entrega única de toda la cantidad reservada, dentro de `[inicio, fin)` con la hora del servidor, a un receptor autorizado de la orden (supervisor o responsable de una actividad abierta, con cuenta activa) y con revalidación transaccional de orden en ejecución autorizada, actividad abierta, recurso habilitado, activo M3 operativo y capacidad física. Devolución total o parcial (por cantidad; individual = 1), con quién devuelve y quién recibe, admitida después del fin. La reserva se libera solo cuando no queda nada pendiente. «Liberar» directo no se admite para entregas M9.3; solo regulariza reservas en uso heredadas sin movimiento de entrega. Cada entrega y devolución deja un movimiento con token idempotente.

**RF-076 (implementado, pendiente de validación).** Mantenimiento, fuera de servicio e inactivación se rechazan mientras existan reservas pendientes o unidades sin devolver, incluidas las devoluciones parciales. El mensaje indica qué cancelar o devolver; nada se cancela ni se libera automáticamente.

**Ocupación.** Durante el período, la reserva compromete su cantidad completa, aunque haya devoluciones parciales (criterio conservador). Tras el fin, solo ocupan las unidades pendientes. Seguimiento de próximas, vencidas y parciales calculado al consultar, sin cron ni penalizaciones.

**RF-077 preparado** (integración completa en M9.4). RF-078, M10 y M11 siguen fuera de alcance.

Decisiones pendientes: política de custodia y receptores, facultad del Operador (hoy solo lectura), escalamiento de usos vencidos, daño o pérdida en la devolución, y concurrencia real en Percona 8.4 (no ejecutada).

Evidencia: `tests/Feature/Recursos/EntregaDevolucionM93Test.php` y pruebas heredadas de reservas; migración `2027_07_03_000001_movimientos_reservas_m93.php`.

### M9.4 — Integración de reservas con cancelaciones, órdenes y cierre técnico M5

**RF-077 (implementado localmente, pendiente de validación).** Cancelar una orden o una actividad se rechaza por completo, sin cambios, si alguna reserva de su alcance está entregada con unidades pendientes (incluidas devoluciones parciales y reservas en uso heredadas): «No se puede cancelar la orden/actividad porque existen recursos entregados pendientes de devolución». Si no las hay, en la misma transacción se cancelan las reservas no entregadas (futuras, en curso o vencidas sin entrega) con actor, fecha y motivo fijo, conservando período, cantidad y recurso; liberadas y canceladas no cambian. La actividad solo afecta a sus reservas. Una cancelación repetida no duplica transiciones, auditoría ni motivos y lo informa. La bitácora registra origen y transición, nunca el motivo libre.

**Cierre técnico (RF-045/RF-046).** Sigue bloqueado con reservadas, entregadas, parciales o heredadas en uso; no bloquea sin reservas o con todas liberadas/canceladas. Devolver no es recepción técnica ni cierra M6, M7 u M8; el control financiero M10 se mantiene.

**Privacidad.** El detalle de la orden y los mensajes de cancelación solo identifican reservas de recursos que la cuenta puede consultar; las demás cuentan en los totales y bloquean igual, con un mensaje genérico. **Permisos.** Se reutilizan las Policies M5/M9: Administrador sin saltarse entregas pendientes, Supervisor en su alcance, Operador sin facultades nuevas, Auditor solo lectura; IDs ajenos, supervisión revocada, cuentas inactivas y llamadas directas a las acciones se rechazan.

Sin migraciones. Concurrencia simulada en SQLite: la carrera real en Percona 8.4 no se ejecutó (RF-073 no certificado). Evidencia: `tests/Feature/Recursos/CancelacionReservasM94Test.php` y pruebas heredadas actualizadas (`IntegracionReservasOperacionesTest`, `RecepcionOrdenesTest`, `EntregaDevolucionM93Test`).

### M10.1 — Presupuestos, partidas y autorización presupuestaria

**RF-079 (implementado localmente, pendiente de validación).** Cada orden de trabajo admite como máximo un presupuesto (`UNIQUE operacion_id`). Mantenimientos preventivos y correctivos (M6) y proyectos (M8) no tienen presupuesto propio: el detalle del plan y del proyecto enlaza al presupuesto de su orden, sin doble conteo. Registrar presupuesto es opcional; no hay umbrales monetarios.

**RF-080 (implementado localmente, pendiente de validación).** Cada presupuesto tiene versiones numeradas 1, 2, 3… con sus partidas (categoría, concepto, cantidad, unidad, precio unitario, importe). Solo el borrador es editable; presentarlo lo vuelve inmutable y la decisión fija su estado (aprobada, devuelta o rechazada). Corregir una versión devuelta o cambiar una aprobada crea la versión N+1 a partir de la anterior, que se conserva con sus partidas y observaciones de revisión. El estimado es el total de la versión vigente; el aprobado es el de la última versión aprobada, que una propuesta posterior pendiente, devuelta o rechazada no sustituye. Ejemplo verificado: v1 500 + 300 = 800, devuelta; v2 600 + 300 = 900, aprobada; v1 se conserva.

**RF-085 (parcial).** Presentar una versión crea una solicitud M5.3 de tipo `presupuestaria`: mismo motor, numeración, estados, decisión, motivos e historial, con alcance y huella de la versión. La decide un supervisor designado aprobador del área (`aprobadores_area`) que cumpla todo esto: tiene el proceso asignado, no supervisa la orden, no es responsable de sus actividades y no preparó ni presentó la versión. El Administrador no aprueba. Una orden con presupuesto no inicia su ejecución sin una versión aprobada, además de la autorización técnica. Regla provisional verificada: si V1 está aprobada y V2 queda en borrador, presentada, devuelta o rechazada, V1 sigue siendo el monto autorizado y el inicio se permite. La propuesta no suspende la autorización mientras la política institucional no lo exija (D-05), y la aprobación presupuestaria nunca sustituye la técnica. Las órdenes sin presupuesto conservan el comportamiento M5, y las ya iniciadas no se bloquean al registrar uno. Pendiente: la regla institucional que haga obligatorio el presupuesto y los aprobadores económicos propios (D-04/D-05).

**Dinero y monedas.**
- Sin float: DECIMAL y `brick/math` (dependencia existente de Laravel).
- Cantidad DECIMAL(12,3) > 0; precio unitario DECIMAL(15,4) ≥ 0; importe y totales DECIMAL(15,2), hasta 9 999 999 999 999,99.
- Importe = cantidad × precio, redondeado HALF_UP a 2 decimales y calculado en el servidor. El total es la suma exacta de los importes.
- Se rechazan NaN, infinito, exponentes, signos, comas, negativos y valores fuera de rango. El navegador no puede enviar importes, totales ni campos internos.
- Moneda explícita por presupuesto, elegida de un catálogo del Administrador (ninguna precargada). Sin multimoneda ni tipos de cambio.
- Categorías configurables; desactivarlas conserva las partidas históricas.

**Permisos.**
- Consultar: Administrador y Auditor (todas); Supervisor (su alcance de área y proceso). El Operador no consulta importes (regla restrictiva por ratificar). *(C-02: la consulta de todas las órdenes por el Auditor es comportamiento provisional del código y contradice D-02; el alcance acordado es la consulta económica de lectura limitada a sus procesos asignados, ver `DECISIONES_D01_D02_D09.md` §2.2 y `DECISIONES_D10_D11.md` §1.2. D-02 / A-04: El acceso económico global que actualmente tiene el Administrador es un comportamiento provisional del código, pendiente de corrección. La regla funcional acordada para SIGO 1.1 permite al Administrador consultar únicamente estados y recuentos técnicos agregados, sin importes, proveedores, comprobantes ni datos bancarios. No puede consultar, descargar, exportar ni gestionar información económica detallada por su rol. Véase `DECISIONES_D01_D02_D09.md` §2.4.)*
- Preparar, versionar y presentar: Administrador y Supervisor del área con el proceso asignado, en órdenes no terminales.
- Catálogos: solo Administrador.
- Desde M10.2 el resumen muestra el comprometido activo y el disponible (ver M10.2).

RF-084 y RF-086 siguen sin implementar; RF-082 se desarrolla en M10.3 y RF-083 en M10.4. `ControlFinancieroOrden` continúa no verificable y el cierre financiero, bloqueado. La concurrencia se simuló en SQLite (bloqueos, escrituras condicionales, unicidad y triggers) y no está certificada en Percona 8.4. Evidencia: `tests/Feature/Presupuestos/` y `tests/Unit/Presupuestos/DineroTest.php`.

### M10.2 — Compromisos económicos, contratos y disponibilidad presupuestaria

**RF-081 (implementado localmente, pendiente de validación).** Un compromiso reserva parte del monto autorizado de una orden para una obligación o adquisición. **No es un gasto ni un pago**: el gasto real se registra por separado en M10.3 y los pagos (RF-083, M10.4) siguen «No disponibles». Cada compromiso pertenece a una orden y a su presupuesto. Puede tener una partida de una versión aprobada y un contrato M8 del proyecto de la orden, y lleva código `COM-AAAA-NNNNN`, concepto, referencia opcional, la moneda del presupuesto, importe original (inmutable), importe vigente, estado, responsable, versión autorizada aplicada, motivo de cierre e historial de movimientos.

**Fuente de cada valor.**
- Estimado: el total de la versión vigente.
- Autorizado: el total de la última versión aprobada.
- Comprometido: la suma del importe vigente de los compromisos **activos**.
- **Disponible = autorizado − comprometido.** Es la capacidad para nuevos compromisos, no dinero en caja.
- Ejemplo verificado: estimado 12 000, autorizado 10 000, compromisos 3 000 + 2 000 → comprometido 5 000, disponible 5 000.
- Ejemplo verificado: C1 4 000 y C2 2 000 activos, C3 1 000 cancelado, C4 500 propuesto → comprometido 6 000, disponible 4 000.
- Los movimientos de ajuste no se suman como compromisos adicionales.

**Estados.** propuesto → activo | cancelado; activo → liberado | cancelado para compromisos no contractuales. Liberado y cancelado son definitivos y dejan el importe vigente en 0, conservando el original, el motivo, el actor y la fecha. La reducción parcial se registra como movimiento. Un compromiso contractual activo no puede reducirse, liberarse ni cancelarse hasta contar con un procedimiento formal verificable que justifique el importe liberado; un motivo libre no basta. Nada se borra.

**Límite (RF-079/080/085).**
- Activar o incrementar exige una versión aprobada y que el importe quepa en el disponible, revalidado dentro de la transacción. Si no cabe, se rechaza sin escribir nada y se informa el importe solicitado, el disponible y el autorizado, con la sugerencia de presentar una nueva versión.
- Una versión pendiente no amplía el límite. Ejemplo verificado: V1 10 000 aprobada, V2 12 000 presentada y 8 000 comprometidos → un compromiso de 3 000 se rechaza; tras aprobar V2, se activa.
- El Administrador tampoco puede omitir el límite. Las excepciones requerirán una política institucional expresa.
- Sin versión aprobada, el compromiso solo puede quedar propuesto. Una orden sin presupuesto no admite compromisos, y no se crean presupuestos de importe cero ni aprobaciones automáticas.

**Reducción del autorizado (§8).** No se aprueba una versión cuyo total sea menor que los compromisos activos. Su presentación sí se permite, y la versión puede devolverse o rechazarse. El rechazo de la aprobación no modifica la solicitud ni la versión autorizada anterior.

**Partidas.** La partida debe pertenecer a una versión **aprobada** del mismo presupuesto, nunca a un borrador ni a otra orden. Las partidas no tienen límite propio, porque M10.1 aprueba un total. Una versión nueva no cambia la partida histórica de un compromiso. Un compromiso sin partida consume el total; M10.3 deberá asignar el gasto a una partida explícita o al compromiso, sin reasignar los existentes.

**Contratos M8.**
- Se reutilizan los contratos y proveedores existentes; no hay un segundo registro.
- El contrato debe pertenecer al proyecto de la misma orden y tener su misma moneda (sin conversiones).
- Para proponer, el contrato puede estar en borrador o formalizado; para activar o incrementar, debe estar formalizado o en borrador con documento contractual de la versión vigente. Un contrato terminado o cancelado no admite compromisos nuevos.
- La suma de los compromisos propuestos y activos de un contrato no supera su valor nominal, de modo que la asignación no se duplica.
- El valor del contrato es informativo y no se suma al comprometido. Ejemplo verificado: contrato 20 000 y autorizado 30 000 → comprometido 20 000, disponible 10 000.
- Los contratos existentes no generan compromisos; vincularlos es una operación explícita y auditada.
- En M8, con compromisos vinculados, el contrato no puede bajar su valor por debajo de lo asignado ni cambiar de moneda.
- Si la orden tiene presupuesto, la formalización del contrato requiere compromisos activos de ese presupuesto que cubran exactamente su valor nominal. Un presupuesto posterior no crea compromisos históricos ficticios y bloquea el inicio de ejecución hasta cubrir los contratos formalizados.
- Terminar o cancelar un contrato no libera su compromiso. La liberación contractual queda bloqueada hasta definir decisión, evidencia e importe exigible con trazabilidad institucional.
- Un contrato pertenece a un solo proyecto y orden, así que no hay asignación entre varias órdenes.

**Sin contrato.** Se admiten compromisos internos (materiales, servicio técnico, adquisición prevista, ejecución interna). No se registra consumo de inventario (RF-078) ni gastos por entregas M9.

### M10.3 — Gastos reales y comprobantes (RF-082, UX-46)

**Implementación local pendiente de validación.** `gastos` registra un costo de la orden central M5 con concepto, descripción, fecha incurrida, moneda del presupuesto, importe DECIMAL, actor, partida y compromiso/contrato cuando corresponden. La misma orden permite consultarlo desde mantenimiento M6, ticket derivado M7 o proyecto M8, sin crear copias. El código `GAS-AAAA-NNNNNN` se genera desde el ID, no mediante `count()+1`.

- Borrador editable (no integra el total); confirmado (costo incurrido, datos económicos inmutables); anulado con motivo (histórico excluido del neto). La corrección crea un gasto nuevo vinculado tras la anulación, conservando comprobantes, movimientos y contexto del original. No se borran registros confirmados.
- Confirmar exige fecha no futura, comprobante privado y compromiso activo de la misma orden y moneda. La suma exacta de gastos confirmados netos imputados al compromiso no puede superar su importe vigente. Un gasto sin compromiso solo puede quedar en borrador. La partida, si se usa, corresponde a una versión aprobada del presupuesto y debe coincidir con la partida del compromiso cuando este la fija. El contrato se deriva del compromiso, nunca del importe nominal como gasto automático.
- Disponible para nuevos compromisos = autorizado − compromisos activos. Gastado es la suma independiente de gastos confirmados no anulados. Registrar o anular no cambia el compromiso ni el disponible; pagado se informa desde M10.4. No se permite reducir un compromiso por debajo de sus gastos confirmados; la liberación total de un compromiso con gasto confirmado queda bloqueada hasta definir liquidación parcial. La cancelación M5 con gasto confirmado se bloquea sin anularlo.
- Comprobantes PDF/JPG/PNG de hasta 10 MB en disco privado, MIME real detectado por el contenido y coherente con la extensión, nombre original saneado, SHA256, autor, fecha, ruta generada y descarga como adjunto por Policy del expediente. No hay URL pública ni sustitución silenciosa; un gasto confirmado o anulado no admite comprobantes nuevos. Un documento repetido en la orden se rechaza por hash, salvo para respaldar la corrección del gasto anulado que ya lo usaba; un fallo después de escribir el archivo activa compensación. Las pruebas usan almacenamiento simulado.
- Una orden con solo borradores puede cancelarse: los borradores quedan como historia sin costo y no se confirman en una orden terminal. Compromisos liberados o cancelados no se imputan; un contrato cancelado no respalda la confirmación de costos nuevos.
- Tokens, huellas y versiones permiten detectar doble envío y formularios obsoletos. Las escrituras se revalidan y serializan por orden/presupuesto; la unicidad y los triggers protegen datos históricos (probados en SQLite; la variante MySQL/MariaDB existe, sin prueba). Percona 8.4 y carreras reales están pendientes de entorno aislado.
- Administrador y Supervisor gestionan dentro de `gestionarPresupuesto`; Auditor consulta dentro de `verPresupuesto`; Operador no recibe acceso financiero por defecto. La autorización se repite en rutas, Actions y descargas. La auditoría usa IDs, actor, estado e importe exacto, sin descripción libre ni contenido binario.
- UX-46 incluye listado paginado y filtrable, conciliación (confirmado neto, borradores y anulados por separado), borrador, ficha, carga/descarga de comprobantes, confirmación, anulación con confirmación explícita, corrección enlazada y movimientos. El resumen separa autorizado, comprometido, disponible y gastado (pagado se añade en M10.4); la orden y el proyecto muestran el gasto confirmado (el proyecto, por moneda) solo a quien consulta el presupuesto. Evidencia: `GastosM103Test`, `GastosIntegridadM103Test` y recorrido Playwright aislado.

Siguen pendientes D-04/D-05/D-10: quién confirma costos, requisitos documentales por concepto, tratamiento de obligaciones y remanentes, anulación y divisas. RF-083 se desarrolla en M10.4; M10.5 implementa conciliación y solicitud, mientras la confirmación de RF-086 y la finalización M5 siguen bloqueadas.

### M10.4 — Pagos parciales y totales (RF-083, RF-068, UX-47)

**Implementación local pendiente de validación.** `pagos` registra un desembolso sobre un gasto confirmado de la orden, con código `PAG-AAAA-NNNNNN` generado desde el ID. La orden, el presupuesto, el compromiso, el contrato y la moneda se derivan del gasto; también se guardan importe DECIMAL, fecha efectiva (distinta de `created_at`), método del catálogo provisional (transferencia, cheque, efectivo, otro), referencia externa, beneficiario, nota, estado y actores (preparó, registró, canceló).

- Un pago no crea gastos, no reduce ni libera compromisos, no modifica contratos y no cierra la orden. Autorizado, comprometido, gastado y pagado son magnitudes distintas. Pendiente = gasto confirmado − pagos registrados, nunca negativo. Ejemplo verificado: autorizado 20,000; compromiso 15,000; G1 8,000; P1 3,000 + P2 2,000 → pagado 5,000, pendiente 3,000, disponible 5,000.
- Los pagos parciales se acumulan hasta cubrir el gasto (3,000 + 2,000 + 3,000 sobre 8,000 → pendiente 0, sin cerrar la orden); cualquier sobrepago se rechaza en la Action y en SQL. Un borrador no cuenta y el saldo se revalida al registrar.
- Registrar exige gasto confirmado y vigente, misma moneda (sin tipos de cambio), fecha no futura ni anterior al costo, evidencia del desembolso, referencia en transferencia o cheque, beneficiario parte del contrato si el gasto es contractual, y referencia no registrada antes para el mismo método, moneda y beneficiario. La factura del gasto no acredita el pago.
- **Limitaciones documentadas.** No hay anticipos, reversión de pagos registrados (sin política de devoluciones, D-05), verificación ni conciliación bancaria, ni cierre M10.5. Solo se cancela un borrador, con motivo. Anular un gasto con pagos registrados o cancelar una orden con pagos registrados se bloquea; no hay reversión automática.
- La referencia es un dato sensible: completa para quien gestiona, enmascarada para quien consulta, escapada en la salida y fuera de URL y de la auditoría. Los comprobantes usan la misma regla privada que M10.3, se conservan tras cancelar y no se duplican al reenviar.
- Administrador y Supervisor gestionan dentro de `gestionarPresupuesto` sin omitir reglas; Auditor consulta y descarga; Operador no tiene acceso; no se crea un rol aprobador. Idempotencia por token, huella y actor; una decisión por pago y tipo.
- UX-47: listado con saldos por gasto, filtros y paginación; formulario con saldo pendiente y moneda no editable; ficha con evidencia, registro con confirmación explícita, cancelación e historial. El presupuesto, los gastos, la orden y el proyecto muestran pagado y pendiente; el contrato muestra valor, comprometido, gastado, pagado y pendiente (RF-068), solo con permiso financiero.
- Las carreras A–H se simulan secuencialmente en SQLite con bloqueos, versiones, unicidad y triggers; no están certificadas en Percona 8.4. Evidencia: `PagosM104Test`, `PagosIntegridadM104Test` y recorrido Playwright aislado.

**Cancelación de órdenes (M5).** Una orden con compromisos activos no se cancela: primero deben liberarse o cancelarse expresamente, con su motivo. Los compromisos propuestos se cancelan con la orden, con un motivo fijo. Sin compromisos, el flujo no cambia, y las reglas de reservas M9.4 se conservan. Una orden terminal no admite nuevas operaciones de compromiso.

**Permisos.**
- Registrar, activar, ajustar, cerrar y vincular: Administrador y Supervisor del área con el proceso asignado (`gestionarPresupuesto`, en órdenes no terminales).
- Consultar: quien consulta el presupuesto, también en el detalle del contrato.
- El Operador no consulta ni escribe, y el Auditor solo lee.
- Los mensajes con importes solo llegan a quien supera la autorización.

**Idempotencia.** Cada operación lleva un token UUID. El mismo token con el mismo contenido no vuelve a escribir. Se rechaza con otro contenido, con otro compromiso, con otra orden o con otro responsable. Un reenvío no altera fechas, motivos ni importes.

**Dinero.** Importe directo: DECIMAL(15,2), mayor que 0, hasta 13 enteros y 2 decimales, con punto decimal y sin exponentes ni separadores. La aritmética usa `Dinero`, sin float.

**Decisiones institucionales adicionales.** D-05 debe definir si todo contrato nuevo exige presupuesto antes de formalizarse y cómo acreditar la extinción parcial o total de una obligación contractual. Mientras tanto, M8 conserva la formalización documental sin presupuesto, pero no concede por ello autorización económica; con presupuesto registrado, la cobertura contractual se comprueba antes de formalizar y antes de iniciar ejecución. Los contratos históricos permanecen consultables y sin compromisos creados de forma automática.

Pendiente: certificar la concurrencia en Percona 8.4 (carreras A–E simuladas en SQLite), la política de excepciones al límite, la consulta del Operador y los aprobadores económicos (D-04/D-05). M10.3–M10.4 registran gastos y pagos; M10.5 aún no confirma cierres. Evidencia: `tests/Feature/Presupuestos/`.

### M10.5 — Conciliación y solicitud de cierre (RF-084; RF-086 parcial; UX-48)

**Conciliación implementada localmente, pendiente de validación.** Por orden canónica se presentan estimado de la versión vigente, última versión aprobada, compromisos activos, gasto confirmado neto y pagos registrados como hechos distintos. Disponible conserva la regla M10.2 (`autorizado − comprometido`); pendiente de pago = `gastado − pagado`; desviación = `gastado − autorizado`; porcentaje = `desviación ÷ autorizado × 100`, a dos decimales HALF_UP, o «No calculable» sin autorizado positivo o sin moneda comparable. Se usa aritmética decimal exacta, sin conversión. Los borradores, anulados, pagos cancelados y comprobantes múltiples no multiplican importes. El compromiso no se libera al gastar o pagar, y su remanente sin gasto se muestra aparte.

**Comprobaciones.** Se evalúan cobertura/autorización del presupuesto, moneda, compromisos propuestos o remanentes, gastos y evidencias, pagos y pendientes, contratos vinculados y estado técnico. El contrato del proyecto cuenta aun sin compromiso ni gasto; un estado «terminado» o «cancelado» no acredita por sí solo que toda obligación dejó de ser exigible. Sin presupuesto ni movimientos se informa «No aplica»; con contrato o movimientos sin presupuesto, «Bloqueado». El hito técnico exigido es `en_revision` con recepción conforme vigente y cierre técnico cumplido, sin consultar recursivamente el control financiero.

**RF-086 parcial.** `conciliaciones_financieras` conserva una fotografía inmutable de cifras, moneda, versión, comprobaciones, actor, fecha y huella. `cierres_financieros` conserva solicitudes con estados `pendiente_autorizacion`, `desactualizado` y `retirado`; la solicitud se rechaza si la huella vista ya es obsoleta. La unicidad impide dos solicitudes pendientes para la misma orden. No existe una facultad definida para confirmar el cierre financiero: `decidirCierreFinanciero` está denegado para todos los roles, la base rechaza el estado «cerrado» y `FinanzasNoDisponibles` mantiene bloqueada la finalización M5. Una fotografía conciliada no sustituye una decisión institucional. La inmutabilidad posterior a un cierre legítimo queda pendiente de esa decisión y su futura implementación.

**UX-48 y permisos.** Administrador y Supervisor dentro de `gestionarPresupuesto` pueden evaluar, solicitar o retirar; Auditor consulta con `verPresupuesto`, Operador no ve importes por defecto. La pantalla presenta métricas, comprobaciones, incidencias, solicitudes y evaluaciones paginadas; las Actions autorizan de nuevo tras bloquear la orden. La auditoría registra referencias y cifras estructuradas sin comprobantes ni datos bancarios. M6, M7 y M8 reutilizan la misma orden y no crean otro costo.

**Pendientes D-04/D-05/D-10.** Ratificar autoridad y separación de funciones para confirmar, extinción formal de obligaciones contractuales, eventual excepción para órdenes históricas sin presupuesto, documentación exigible, correcciones posteriores al cierre y alcance de reportes consolidados por activo/partida. La concurrencia real y los triggers MySQL/Percona 8.4 deben probarse en un entorno aislado antes de certificar producción. Evidencia local: `ConciliacionM105Test` y `ConciliacionIntegridadM105Test` sobre SQLite aislado.
