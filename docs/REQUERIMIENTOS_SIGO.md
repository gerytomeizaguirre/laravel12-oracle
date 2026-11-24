# SIGO — Especificación de requerimientos actualizada

**Fecha:** 24 de noviembre de 2026  
**Estado:** propuesta de requisitos para revisión del asesor; separar obligaciones de propuestas.  
**Producto:** Sistema Integral de Gestión de Operaciones, Mantenimiento y Proyectos.  
**Documentos relacionados:** [ARQUITECTURA_SIGO.md](ARQUITECTURA_SIGO.md), [MAPA_PANTALLAS.md](MAPA_PANTALLAS.md), [PLAN_DESARROLLO.md](PLAN_DESARROLLO.md).

## 1. Alcance y fuentes

El caso solicita un software que centralice planificación, ejecución y seguimiento de mantenimiento preventivo/correctivo, tickets y proyectos internos/externos/mixtos, por área/proceso/subárea/activo, con responsables, metas, periodicidades, avances, evidencias, contratos, pagos, presupuesto y reportes. Complementariamente exige catálogos configurables desde administración y navegación **«¿Qué va a trabajar hoy?»** con proceso → subárea opcional → activo opcional → actividad → acción. El diagrama exige autorización, revisión de conformidad y cierre técnico/financiero.

Se consideran: `Caso_Practico_Gestion_Operativa_Dinamica.docx`, `Catalogo_Generico_ERP_Gestion_Operativa.xlsx`, `Catalogo_ERP_Dinamico_Referencia.xlsx`, `Matriz_Activos_Criticos_Limpia_Ejemplo.xlsx`, `Flujo_Completo_ERP_Gestion_Operativa.pdf` y código SIGO M1–M4 previamente validado. Los datos genéricos de los Excel (8 procesos, 43 activos-tipo, 345 actividades) **no son límites ni registros reales**. No aparecen subáreas definidas. La matriz no demuestra ejecuciones ni responsables reales.

**Prioridades:** P0 = indispensable para demostrar el caso completo; P1 = importante, desarrollable tras núcleo; P2 = evolución opcional. Las P0 son una **propuesta de alcance académico** y requieren validación de tiempo con el asesor; no equivalen automáticamente a lo que ya funciona.

**Etiquetas de procedencia:** BASE (SIGO previo), CASO (enunciado), DIN (configuración dinámica), CAT (Excel), MATRIZ (matriz semanal), FLUJO (flujogramas), PROP (diseño sugerido), PEND (solo si lo autoriza el asesor).

## 2. Requerimientos funcionales trazables

Cada fila indica un criterio de aceptación susceptible de convertirse en prueba Feature, Unit o demostración manual. Donde existan alternativas de negocio, consultar la sección de decisiones abiertas.

### M1 — Acceso y usuarios
| ID | Prioridad | Requerimiento | Criterio de aceptación | Origen |
|---|---|---|---|---|
| RF-001 | P0 | Autenticar y cerrar sesión de usuarios activos | Una cuenta válida entra; una desactivada o anónima no accede a rutas privadas. | BASE |
| RF-002 | P0 | Administrar cuatro roles iniciales | Administrador, Supervisor, Operador y Auditor mantienen sus permisos y alcance. | BASE |
| RF-003 | P0 | Gestionar cuentas por invitación segura | Alta sin contraseña predeterminada; token temporal de un solo uso. | BASE |
| RF-004 | P0 | Proteger el último administrador activo | Un cambio de rol/estado no deja cero administradores activos. | BASE |
| RF-005 | P0 | Restringir consultas por rol, área, proceso y asignación | Acceso directo por ID/descarga/exportación no elude la política. | DIN |

### M2 — Organización y procesos
| ID | Prioridad | Requerimiento | Criterio de aceptación | Origen |
|---|---|---|---|---|
| RF-006 | P0 | Mantener áreas administrativas separadas de procesos | Se registran estructuras distintas y se enlaza responsable sin fusionar conceptos. | CASO |
| RF-007 | P0 | Crear, editar y desactivar procesos dinámicos | Un proceso nuevo aparece para usuarios habilitados sin modificar código ni hacer deploy. | DIN |
| RF-008 | P0 | Admitir número abierto de procesos | Sin límite de ocho ni enumeraciones fijas en PHP. | DIN |
| RF-009 | P0 | Crear subáreas opcionales bajo un proceso | Un proceso opera con cero o múltiples subáreas. | DIN |
| RF-010 | P0 | Filtrar subáreas por proceso activo | No se pueden seleccionar subáreas de otro proceso. | DIN |
| RF-011 | P0 | Gestionar responsables y permisos por área/proceso | Una cuenta no ve procesos fuera del alcance autorizado. | DIN |
| RF-012 | P0 | Conservar historia al inactivar proceso/subárea | No aparece para nuevas órdenes, pero lo histórico permanece consultable. | DIN |
| RF-013 | P1 | Buscar, filtrar y paginar procesos y subáreas | Listas devuelven datos persistidos y respetan visibilidad. | PROP |

### M3 — Activos y equipos
| ID | Prioridad | Requerimiento | Criterio de aceptación | Origen |
|---|---|---|---|---|
| RF-014 | P0 | Registrar tipos genéricos de activos | Tipos de referencia pueden importarse sin confundirlos con equipos físicos. | CAT |
| RF-015 | P0 | Crear activos individuales identificados | Dos equipos del mismo tipo conservan IDs e historiales distintos. | CASO |
| RF-016 | P0 | Asociar activo a proceso y subárea opcional | No puede pertenecer a subárea de otro proceso. | DIN |
| RF-017 | P0 | Registrar ficha técnica y ubicación | La ficha almacena código, descripción, estado y atributos básicos configurados. | DIN |
| RF-018 | P0 | Conservar historial de equipo inactivo | Inactivar no borra intervenciones, tickets, costos ni documentos. | DIN |
| RF-019 | P1 | Registrar mediciones/lecturas por activo | Lecturas con fecha, valor y unidad quedan disponibles para análisis histórico. | CASO |
| RF-020 | P1 | Vincular recurso reservable con activo cuando aplique | Un equipo no necesita tener dos fichas físicas inconsistentes. | PROP |

### M4 — Catálogo de actividades y programación
| ID | Prioridad | Requerimiento | Criterio de aceptación | Origen |
|---|---|---|---|---|
| RF-021 | P0 | Configurar actividades por proceso, subárea, tipo o activo | La actividad aplicable se muestra sin crear código nuevo. | DIN |
| RF-022 | P0 | Definir descripción, meta y criterio de cumplimiento | Una plantilla especifica qué se hace y cómo comprobarlo. | CASO |
| RF-023 | P0 | Definir periodicidad explícita | Almacena regla estructurada de días/semanas/meses/años o uso, no solo texto. | CAT |
| RF-024 | P0 | Permitir actividades sin activo | Un proyecto/trabajo puede asociarse directamente a proceso o subárea. | DIN |
| RF-025 | P0 | Separar plantilla de actividad ejecutada | Editar una plantilla no reescribe registros históricos de actividades. | PROP |
| RF-026 | P0 | Normalizar frecuencias ambiguas antes de activar | «Por definir», «Bimensual» y combinadas requieren elección explícita. | CAT |
| RF-027 | P1 | Generar agenda periódica idempotente | Ejecutar dos veces el planificador no crea dos órdenes por ocurrencia. | MATRIZ |
| RF-028 | P1 | Programar por horas/km o fecha | Una lectura de uso puede disparar la próxima actividad según regla aprobada. | MATRIZ |
| RF-029 | P1 | Visualizar calendario mensual y semanal real | Los trabajos muestran fechas reales, sin cuatro semanas fijas por mes. | MATRIZ |

### NAV — Inicio dinámico
| ID | Prioridad | Requerimiento | Criterio de aceptación | Origen |
|---|---|---|---|---|
| RF-030 | P0 | Mostrar «¿Qué va a trabajar hoy?» tras acceder | La pantalla permite iniciar un trabajo desde el contexto de negocio. | DIN |
| RF-031 | P0 | Recorrer proceso → subárea opcional → activo opcional → actividad → acción | Cada selector depende de los valores anteriores y se valida en servidor. | DIN |
| RF-032 | P0 | Filtrar activos del proceso/subárea elegidos | Activos ajenos o inactivos no se ofrecen ni se aceptan por POST. | DIN |
| RF-033 | P0 | Filtrar actividades aplicables al contexto | No se proponen actividades incompatibles ni duplicadas. | DIN |
| RF-034 | P0 | Permitir crear proyecto u orden sin activo | El formulario conserva proceso/subárea y permite activo_id nulo. | DIN |
| RF-035 | P0 | Ocultar acciones no autorizadas | Menú y rutas utilizan la misma política de permisos. | DIN |
| RF-036 | P1 | Permitir consultar el historial desde el recorrido | Se consulta el expediente del activo/proceso sin crear nueva orden. | FLUJO |

### M5 — Órdenes de trabajo
| ID | Prioridad | Requerimiento | Criterio de aceptación | Origen |
|---|---|---|---|---|
| RF-037 | P0 | Crear orden de trabajo con proceso y tipo | Contiene objetivo, metas, fechas, responsable y tipo de gestión válido. | CASO |
| RF-038 | P0 | Reutilizar estados existentes de operación | Borrador, planificada, ejecución, revisión, finalizada/cancelada con transiciones. | BASE |
| RF-039 | P0 | Planificar tareas, responsable, modalidad y recursos | Registro no permite período incoherente ni asignación fuera del alcance. | FLUJO |
| RF-040 | P0 | Registrar solicitudes de autorización | Aprobación técnica y presupuestaria por actor con decisión fechada. | FLUJO |
| RF-041 | P0 | Impedir ejecución si falta autorización obligatoria | El backend rechaza transición aunque se manipule interfaz. | FLUJO |
| RF-042 | P0 | Devolver solicitud para corregir y reenviar | Se conserva historial de observaciones y versiones autorizadas. | FLUJO |
| RF-043 | P0 | Registrar tareas, avances, notas y evidencias | Se reutiliza el núcleo M4 anterior y acceso por responsable. | BASE |
| RF-044 | P0 | Solicitar recepción/conformidad | Un rechazo lleva a corrección/reprogramación y no permite cierre final. | FLUJO |
| RF-045 | P0 | Validar cierre técnico y financiero | El cierre verifica tareas, evidencia, recursos, incidencias, costos y recepción según política. | FLUJO |
| RF-046 | P0 | Preservar trazabilidad ante reprogramación y cancelación | Historial mantiene antes/después, motivo y autor donde corresponde. | BASE |
| RF-047 | P1 | Vincular trabajo a activo o solo a proceso/subárea | La orden permite ambos escenarios y valida coherencia de relaciones. | DIN |

### M6 — Mantenimiento
| ID | Prioridad | Requerimiento | Criterio de aceptación | Origen |
|---|---|---|---|---|
| RF-048 | P0 | Registrar plan preventivo por activo o alcance | Plan enlaza plantilla, frecuencia, responsable, requisitos y estado. | CASO |
| RF-049 | P0 | Generar programación preventiva | Una ocurrencia produce orden sin duplicación. | MATRIZ |
| RF-050 | P0 | Crear mantenimiento correctivo desde ticket | El ticket origen queda vinculado a la intervención. | CASO |
| RF-051 | P0 | Registrar intervención realizada | Se guarda diagnóstico, resultado, fechas, responsables, evidencia y costo. | CASO |
| RF-052 | P0 | Consultar mantenimiento pendiente, vencido y realizado | Filtros según activo, proceso y período retornan estado calculado. | CASO |
| RF-053 | P0 | Conservar historial cronológico de cada equipo | El detalle muestra intervenciones, fallas y gastos relevantes. | CASO |
| RF-054 | P1 | Guardar lecturas y duración de indisponibilidad | Datos utilizables en tendencias históricas, no predicción inventada. | CASO |
| RF-055 | P1 | Reprogramar plan o intervención con motivo | Reprogramación deja trazabilidad y no altera órdenes ya cerradas. | FLUJO |

### M7 — Tickets e incidencias
| ID | Prioridad | Requerimiento | Criterio de aceptación | Origen |
|---|---|---|---|---|
| RF-056 | P0 | Registrar ticket de falla o solicitud | Creado con solicitante, proceso, activo opcional, descripción y fecha. | CASO |
| RF-057 | P0 | Clasificar prioridad y estado del ticket | Triage y asignación con historial de responsables. | FLUJO |
| RF-058 | P0 | Asociar ticket a mantenimiento o proyecto | Relación conserva ticket de origen y seguimiento. | FLUJO |
| RF-059 | P0 | Registrar acciones de atención y evidencia | Adjuntos privados, notas, actor y línea de tiempo. | CASO |
| RF-060 | P0 | Resolver y cerrar con verificación | Cierre deja resolución, fecha y responsable; impedir cierre sin datos obligatorios. | FLUJO |
| RF-061 | P1 | Consultar tiempos de respuesta/resolución | Indicadores calculados desde marcas temporales registradas. | PROP |

### M8 — Proyectos, contratos y ejecutores
| ID | Prioridad | Requerimiento | Criterio de aceptación | Origen |
|---|---|---|---|---|
| RF-062 | P0 | Registrar proyecto con objetivo y alcance | Proyecto corresponde a proceso/subárea, activo opcional y orden central. | CASO |
| RF-063 | P0 | Registrar modalidad interna, externa o mixta | Modalidad controla qué datos y ejecutores se deben registrar. | CASO |
| RF-064 | P0 | Administrar catálogo de proveedores/contratistas | Alta, estado, contacto y documentación no sensible obligatoria. | CASO |
| RF-065 | P0 | Registrar contratos y vigencias | Valor, plazos, partes, documentos y referencias a proyecto. | CASO |
| RF-066 | P0 | Asignar hitos y entregables | Cada entregable tiene responsable, fecha y estado de conformidad. | CASO |
| RF-067 | P0 | Distribuir trabajo mixto por responsable interno/externo | Hitos/actividades identifican ejecutor y contribución sin doble coste. | FLUJO |
| RF-068 | P0 | Vincular pagos contractuales a obligaciones | Pago y entrega corresponden a contrato y no se confunden con gasto. | CASO |
| RF-069 | P0 | Registrar recepción o no conformidad | Rechazo devuelve para corrección con evidencia. | FLUJO |
| RF-070 | P1 | Registrar garantías contractuales | Vigencia, cobertura y documentos consultables. | FLUJO |
| RF-071 | P1 | Comparar avance físico y financiero | Presentar porcentajes diferenciados; no promediar dinero y tareas. | FLUJO |

### M9 — Recursos y reservas
| ID | Prioridad | Requerimiento | Criterio de aceptación | Origen |
|---|---|---|---|---|
| RF-072 | P0 | Crear recursos individuales y por cantidad | Disponibilidad y estado se calculan desde datos reales. | BASE |
| RF-073 | P0 | Validar conflictos y capacidad en transacción | Reservas simultáneas no superan capacidad y contiguas no chocan. | PROP |
| RF-074 | P0 | Relacionar reserva a orden y opcionalmente actividad | Recurso no puede asociarse a trabajo de área no autorizada. | BASE |
| RF-075 | P0 | Proteger entregas dentro de período | Una entrega anticipada se rechaza y se registra por nueva reserva. | PROP |
| RF-076 | P0 | Bloquear mantenimiento con unidades reservadas/en uso | Exigir resolver compromisos previos; no borrar historial. | PROP |
| RF-077 | P0 | Cancelar futuras reservas al cancelar actividad/orden | Impide cancelar si existe uso en curso sin liberación. | PROP |
| RF-078 | P1 | Registrar consumos de materiales si son aprobados | Alcance separado del recurso retornable; no asumir que existe. | PEND |

### M10 — Control económico
| ID | Prioridad | Requerimiento | Criterio de aceptación | Origen |
|---|---|---|---|---|
| RF-079 | P0 | Registrar presupuesto por orden/mantenimiento/proyecto | Importe y partidas vinculadas a trabajo, con aprobación. | CASO |
| RF-080 | P0 | Registrar costo estimado y presupuesto aprobado por separado | Se preserva versión estimada y monto autorizado. | FLUJO |
| RF-081 | P0 | Registrar compromisos y contratos | Un monto comprometido no se asume gasto ni pago. | FLUJO |
| RF-082 | P0 | Registrar gastos reales y comprobantes | Gasto con concepto, fecha, moneda, monto y trabajo; adjunto protegido. | CASO |
| RF-083 | P0 | Registrar pagos parciales/totales | Pagos vinculados a obligación/gasto/contrato y sin doble conteo. | CASO |
| RF-084 | P0 | Comparar previsto vs real y calcular desviación | Total por trabajo/proceso/activo coincide con movimientos vigentes. | CASO |
| RF-085 | P0 | Solicitar autorización presupuestaria | Impedir ejecución cuando se requiera y no esté aprobada. | FLUJO |
| RF-086 | P0 | Registrar cierre financiero | Dejar costo final y obligaciones conciliadas según regla acordada. | FLUJO |
| RF-087 | P1 | Aplicar moneda configurada para empresa | No fijar una divisa ni tasas de cambio inventadas. | PROP |

### M11 — Gestión gerencial e informes
| ID | Prioridad | Requerimiento | Criterio de aceptación | Origen |
|---|---|---|---|---|
| RF-088 | P0 | Dashboard filtrado por rol, proceso y período | Conteos solo consideran registros autorizados. | CASO |
| RF-089 | P0 | Reportar metas y cumplimiento | Numerador/denominador y corte temporal documentados. | CASO |
| RF-090 | P0 | Mostrar mantenimientos realizados y vencidos | Lista se reconcilia con planes y ejecuciones. | CASO |
| RF-091 | P0 | Mostrar avance físico y financiero por proyecto | Separar indicadores de entregables y dinero. | CASO |
| RF-092 | P0 | Mostrar presupuesto frente a gasto real | No sumar pagos de nuevo como gastos. | CASO |
| RF-093 | P0 | Mostrar uso de recursos y reservas | Indicadores basados en ocupación y estados vigentes. | CASO |
| RF-094 | P0 | Exportar PDF y Excel autorizados | Exportación respeta filtros y alcance del usuario. | PROP |
| RF-095 | P1 | Consultar historial por proceso/activo/trabajo | Presentar activos inactivos y operaciones cerradas cuando autorizado. | DIN |
| RF-096 | P1 | Incluir indicadores históricos para futuro predictivo | Tendencias sin atribuir capacidad predictiva automática. | CASO |

### SRV — Transversales
| ID | Prioridad | Requerimiento | Criterio de aceptación | Origen |
|---|---|---|---|---|
| RF-097 | P0 | Registrar auditoría de acciones relevantes | Autor, fecha, entidad, transición y campos permitidos; nunca secretos. | BASE |
| RF-098 | P0 | Almacenar evidencias privadas | Sin URL pública directa; validación de MIME, tamaño y permiso por objeto. | BASE |
| RF-099 | P0 | Conservar datos e historial al inactivar | No borrar trabajos/costos/referencias por cambios de catálogo. | DIN |
| RF-100 | P0 | Configurar tipos de gestión sin listas fijas | Alta de tipo compatible con motor de flujo aprobado, sin inventar pantallas dinámicas. | DIN |
| RF-101 | P1 | Emitir notificaciones internas en eventos relevantes | Asignaciones, aprobaciones, vencimientos y devoluciones con destinatario autorizado. | PROP |
| RF-102 | P0 | Rechazar manipulación de IDs, estado y campos internos | Form Requests y Policies validan cada ruta, incluida descarga/exportación. | BASE |
| RF-103 | P0 | Probar migraciones aditivas y reversibles | Los tests confirman conservación de usuarios, operaciones y evidencias previas. | PROP |

**Total de RF propuestos: 103**. Los ID identifican requisitos para revisión; no son evidencia de implementación.

## 3. Requerimientos no funcionales

| ID | Atributo | Condición verificable propuesta | Estado de definición |
|---|---|---|---|
| RNF-01 | Compatibilidad | Laravel 12, PHP 8.4, Blade, Tailwind 4, Vite, SQLite local y Percona MySQL 8.4 objetivo. | Base técnica existente |
| RNF-02 | Autorización | Rutas, listados, detalles, descargas y exportaciones comparten controles por rol/área/proceso/asignación. | Obligatorio |
| RNF-03 | Contraseñas | Hash seguro, tokens temporales de un uso, recuperación sin revelar existencia de cuentas. | Existente |
| RNF-04 | Privacidad | Evidencias, contratos y facturas fuera de `public/`; descargas autorizadas, sin `APP_DEBUG` en producción. | Obligatorio |
| RNF-05 | Auditoría | Registrar actor, fecha UTC, entidad y transición sin secretos ni contenidos libres sensibles. | Obligatorio |
| RNF-06 | Integridad | Relaciones FK, restricciones de estado, invariantes y transacciones atómicas. | Obligatorio |
| RNF-07 | Concurrencia | Simular secuencialmente y probar paralelismo real sobre Percona aislado (reservas, generación de ocurrencias, autorizaciones). | Pendiente de verificar |
| RNF-08 | Rendimiento | Paginación, filtros indexados y consulta eficiente; medir objetivo de respuesta con volumen real antes de fijar SLA. | Propuesta |
| RNF-09 | Accesibilidad | Teclado, etiquetas, validación legible, contraste y diseño responsivo en flujos esenciales. | Obligatorio |
| RNF-10 | Disponibilidad | Despliegue con backups, restauración verificada, logs y monitoreo acordado. | Pendiente de producción |
| RNF-11 | Persistencia | Evidencias en `SIGO_ARCHIVOS_PRIVADOS_RUTA` compartida entre releases al desplegar con Dploy. | Configuración existente |
| RNF-12 | Protección de datos | Mínimo privilegio, no almacenar credenciales en repositorio, ocultar información de terceros en vistas. | Obligatorio |
| RNF-13 | Internacionalización | Interfaz en español; horas UTC persistidas y zona de presentación configurada; fechas civiles sin desplazamiento accidental. | Propuesta |
| RNF-14 | Versionado | Migraciones aditivas; preservar `main`/producción y datos de M1–M4; Git en rama separada. | Obligatorio |
| RNF-15 | Pruebas | Suite PHPUnit sin regresiones, Pint, compilación Vite y pruebas de permisos negativos, integridad, importación y reversibilidad. | Obligatorio |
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
| M5 anterior | Desarrollo inicial, sin commit ni validación local final | Revisar políticas, concurrencia, reservas y adaptación a órdenes. |
| Tickets, mantenimientos, proyectos, finanzas | Sin implementación confirmada en esta conversación | Nuevos módulos; no reportarlos como terminados. |
| Dashboard, PDF/XLSX, notificaciones y consulta de auditoría | Planificados | Deben diseñarse e implementarse, respetando permisos. |

## 7. Decisiones abiertas y criterios de salida

**Pendientes del asesor:** jerarquía de subáreas; periodicidades ambiguas («bimensual»/mixtas); dispositivo físico vs clase; obligatoriedad de métricas de uso; aprobaciones y límites monetarios; criterios de conformidad; qué constituye cierre financiero; moneda; contratos mixtos y pagos parciales; permisos de aprobador; retención documental; KPI obligatorios; definición de «otro tipo de gestión» y si necesita flujo personalizado.

**Criterio de salida del rediseño documental:** asesor acepta los 11 módulos y el recorrido dinámico, P0 se prioriza de acuerdo con plazo real, se aprueba mapa de pantallas, y el modelo de datos aditivo preserva pruebas/registros de SIGO anterior. **Criterio de salida de implementación:** los casos CU-01 a CU-10 funcionan sobre datos de prueba en BD real, suite regresiva pasa y Percona aislado valida concurrencia antes de publicar.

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

`CASO` y `DIN` proceden del DOCX; `CAT` del Excel genérico/dinámico; `MATRIZ` de la matriz académica; `FLUJO` del PDF de dos páginas y la hoja FLUJO DEL SISTEMA; `BASE` de los módulos previos y su documentación. `PROP` y `PEND` son decisiones de diseño, no instrucciones obligatorias del caso. **No fijar ejemplos de la fuente como catálogos únicos ni afirmar funciones de prototipo como implementadas.**
