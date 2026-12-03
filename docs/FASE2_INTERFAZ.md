# SIGO · Fase 2 — Modernización visual, responsive y experiencia de usuario

Etapa de implementación local sobre `feature/sigo-11-fase6-integracion` (HEAD `27ffe0a`, sin commit). Cambios de
presentación y comportamiento visual: sin migraciones, sin dependencias nuevas, sin cambios de rutas, permisos ni reglas
de negocio. Regresión definitiva y despliegue quedan para una etapa posterior autorizada.

## 1. Sistema visual unificado (`resources/css/app.css`)

- Color de marca `marca-*` (azul institucional) sobre neutros pizarra; tipografía Segoe UI/sistema a 15 px.
- Componentes CSS reutilizables: `.boton`, `.boton-secundario`, `.boton-peligro`, `.boton-fantasma`, `.boton-sm`,
  `.campo`, `.ayuda`, `.error-campo`, `.panel`, `.indicador`, `.encabezado-pagina`, `.titulo-pagina`, `.antetitulo`,
  `.subtitulo`, `.etiqueta` (+ `-neutra/-info/-exito/-aviso/-peligro`), `.alerta` (+ variantes), `.vacio`, `.barra`,
  `.girador`, `.tabla`, `.tabla-contenedor`, `.tabla-apilable` (filas como tarjetas en celular con `data-etiqueta`),
  `.menu-enlace`, `.menu-grupo`.
- Componentes Blade: `x-icono` (iconos SVG propios, decorativos salvo `etiqueta`), `x-grafico-barras` (barras accesibles
  con cifras en texto), `x-modal` (diálogo nativo, foco, Escape, cierre en fondo, aviso de datos sin guardar),
  `x-avisos` y `x-campo` (ayuda y errores asociados con `aria-describedby`).
- Todos los títulos de página usan `.titulo-pagina`; los botones ad hoc más frecuentes se migraron a las clases comunes.

## 2. Navegación y responsive

- Menú lateral con iconos, mismas 17 opciones y mismas condiciones de visibilidad; en < 1024 px es un panel deslizable
  («Menú»), con fondo, Escape, retorno del foco e `inert` cuando está cerrado.
- Encabezado fijo con ubicación contextual (grupo / apartado), campana y menú de perfil (rol visible).
- Sin `overflow-x: hidden` global: cada tabla ancha se desplaza dentro de su contenedor (`app.js` envuelve las tablas
  sin contenedor). Los textos `sr-only` dentro de contenedores desplazables ya no ensanchan la página (causa del desborde
  del Gantt). Notificaciones: filtros a ancho completo (causa de su desborde).

## 3. Inicio

- Panel: agenda personal (Operador y Supervisor, solo tareas propias), indicadores con icono, «Resumen gráfico» con
  mantenimientos por estado y por tipo, tareas terminadas/a tiempo/atrasadas (Operador: solo las suyas) y activos por
  criticidad de su infraestructura. Consultas en `App\Queries\Mantenimientos\GraficosPanel`, con `visiblePara`.
- Campana: panel adaptable al ancho del celular, fecha relativa, estado leído/no leído, «Marcar como leída» por aviso
  (ruta existente `notificaciones.leer`, que solo encuentra avisos propios), «Ver todas», cierre con botón/Escape/clic fuera.
- «¿Qué vas a trabajar hoy?»: agenda con contadores enlazados, secciones Atrasadas → Para hoy → Próximos 7 días, tarjetas
  con franja y palabra de estado (no solo color) y accesos directos permitidos.

## 4. Formularios, modales y respuesta

- Confirmaciones `data-confirmar` en diálogo accesible (Cancelar con foco inicial; botón rojo en acciones destructivas).
- Asterisco visible en campos `required`; mensaje general «No se pudo guardar. Revisa los campos señalados…».
- Envío: girador en el botón pulsado, segundo envío ignorado, nada se deshabilita (se conservan `name/value` y lo
  escrito); liberación al volver atrás o a los 20 s. Aviso «El reporte está siendo preparado…» en descargas y
  «Subiendo archivo…» en cargas.
- Páginas de error 404/500/503 autónomas y sin detalles técnicos (403/419/429 ya existían).
- Áreas: activar/desactivar con motivo dentro de un modal (misma ruta y validación; reabre con error).

## 5. Módulos

- Mantenimientos: barra de avance en el listado; en la ficha, situación Programado → En ejecución → Tareas completadas →
  Finalizado (solo informativa: completar tareas no finaliza; no hay verificación pendiente en el flujo vigente).
- Tareas: etiquetas «Atrasada»/«Hoy», botón «Registrar avance»; la lista de tareas del mantenimiento se apila en celular.
- Proyectos: «¿Qué sigue?» con pasos numerados y estado Disponible/No disponible (mismas reglas `SiguientePasoProyecto`).
- Activos: identidad y estados arriba; secciones (mantenimientos, medidores, indisponibilidad, inspecciones, QR) como botones.
- Tickets: etiquetas comunes de origen y estado.
- Presupuesto anual: barra por área gastado/reservado/disponible, distribución por áreas y mayores gastos reales por
  mantenimiento y por proyecto (solo movimientos `gasto`, áreas visibles), con aviso de que no está conciliado con M10.

## 6. Reportes

- PDF: encabezado textual (sin logotipo inventado), identificador del reporte, metadatos en recuadro, cabecera de tabla
  institucional, filas alternas, totales destacados; paginación y pie existentes.
- XLSX: título y metadatos con estilo, encabezado de columnas con fondo y borde, filtro automático y encabezado fijo.
  Mismas filas, tipos de celda y protección frente a fórmulas. Matriz anual («Ruta de trabajo») sin cambios.

## 7. Limitaciones y pendientes

- Accesibilidad revisada con navegador automatizado (teclado del menú, foco, contraste por diseño); no se ejecutó una
  herramienta automática de auditoría WCAG (no hay una instalada) ni lector de pantalla real.
- XLSX validado estructuralmente (XML bien formado, filtro y panel fijo); no hay Excel/LibreOffice local para abrirlo.
- La ficha del activo no enlaza a tickets filtrados por activo: la bandeja no tiene ese filtro (cambiarlo excede lo visual).
- Muchas vistas secundarias conservan maquetación propia; heredan los estilos comunes de campos, botones y paneles.

## 8. Continuación — proyectos internos, externos y mixtos

Sin IA (Gemini/ML aplazados) y sin tocar el mantenimiento predictivo. Base existente reutilizada: modalidad declarada
(`ModalidadProyecto`), entregables con `tipo_ejecucion` y asignaciones de ejecutor (`asignaciones_ejecutor`: usuario
interno, o proveedor con su contrato), varios contratos por proyecto (`contratos.proyecto_id`) y la preparación M8
(`PreparacionModalidadProyecto`), que ya bloquea el inicio.

### Migración propuesta (aditiva, no aplicada en Oracle)

`2028_12_01_000001_agregar_justificacion_mixta_proyectos`: `proyectos.justificacion_mixta` y
`versiones_proyecto.justificacion_mixta`, `TEXT NULL`. No rellena datos: los proyectos mixtos anteriores quedan sin
justificación y la ficha la pide. `down()` elimina solo esas dos columnas. Validada en SQLite y en Percona 8.4 desechable.

### Justificación de la ejecución mixta

- Alta y edición: sección visible solo con «Mixta»; opcional en borrador; si se escribe, mínimo 30 caracteres (sin
  espacios sobrantes, máximo 3000). En otras modalidades se ignora y se guarda vacía.
- Se exige al planificar (borrador → planificada, `CambiarEstadoOperacion` vía `impedimentoParaPlanificar`) y al iniciar
  (nuevo requisito `justificacion_mixta` de la preparación). Interna y externa no la requieren.
- Proyecto mixto histórico ya planificado: la ficha muestra la advertencia y permite registrarla desde un modal
  (`PATCH proyectos/{proyecto}/justificacion`, `ProyectoPolicy::justificar`: Supervisor que gestiona el proyecto, solo
  mixtos en borrador o planificada). Cada registro publica la versión N+1 con autor y queda en auditoría.
- Mensajes comprensibles: «No puedes planificar/iniciar el proyecto … porque todavía falta …».

### Distribución de responsabilidades

Sección de la ficha que reagrupa los entregables vigentes por parte ejecutora (sin otra estructura de tareas): interno
(responsable por asignación o actividad M5), externo (proveedor, contrato con su estado y enlace si se puede consultar,
seguimiento institucional = coordinador o, si no hay, supervisor de la orden). Una actividad conjunta se divide en
entregables distintos. Interna muestra solo el grupo interno; externa, solo el externo.

### Costos del proyecto (`App\Queries\Proyectos\CostosProyecto`)

Por moneda: gasto confirmado y compromiso pendiente (activo/cumplido menos lo gastado imputado), separados en
contratación externa (con contrato) y trabajo sin contrato; total = gasto + pendiente (sin doble conteo). «No hay costos
registrados para este concepto» cuando no hay filas. Solo con `OperacionPolicy::verDetalleEconomico` (Administrador no;
Operador no). No incluye salarios internos (SIGO no los registra) ni los movimientos del presupuesto anual de la obra.

### Visual

Avance (entregables conformes) con barra en la ficha, contratos con estado, mensaje claro para proyectos internos, 29
tablas secundarias migradas a la clase común `.tabla` (conservan su ancho mínimo y su contenedor desplazable).

### Limitaciones

- Un contrato pertenece a un solo proyecto (se registra desde él); no hay «vincular» un contrato existente de otro
  proyecto. No se cambió esa cardinalidad.
- El responsable institucional de seguimiento se deriva de la coordinación; no hay designación por entregable.
- Las cifras de costos no están conciliadas con el cierre financiero M10 (se presentan como registradas).

## 9. Continuación — menú por grupos y auditoría funcional de CRUD

Trabajo local sin commit sobre `feature/sigo-11-fase6-integracion` (HEAD `27ffe0a`). Respaldo previo del árbol de trabajo
en el scratchpad de la sesión (`respaldo-crud-20261203T083845`).

### 9.1 Menú

Inicio (Panel de control, Notificaciones, Reportes, ¿Qué vas a trabajar hoy?) · Organización (Áreas, Subáreas,
Infraestructuras críticas, Activos, Tareas) · Operaciones (Mantenimientos, Tickets, Proyectos) · Planificación (Calendario) ·
Administración (Usuarios) · Contratación (Contratos; proveedores dentro) · Finanzas (Monedas, Presupuestos) · Perfil (Mi
perfil, Cerrar sesión). Solo se movieron enlaces: rutas, permisos y alcance por área no cambian. El menú de la cuenta de la
cabecera se conserva, por lo que hay dos formularios de cierre de sesión.

### 9.2 Cambios por módulo

- **Áreas / Subáreas:** ficha del área con «Estructura del área» (subáreas, infraestructuras con «Registrar
  infraestructura», activos). La subárea muestra sus infraestructuras y no se desactiva con infraestructuras vigentes.
- **Infraestructuras críticas:** nuevo estado `dada_de_baja` (valor del enum, sin cambio de esquema) con «Dar de baja» y
  «Reactivar» (Administrador, motivo, auditoría `infraestructura.*`). No se da de baja con activos habilitados o
  mantenimientos abiertos; dada de baja no admite activos nuevos ni edición. No se borra.
- **Reportar falla** desde la infraestructura: crea un ticket M7 de tipo falla con `infraestructura_id`, sin activo si quien
  reporta no lo sabe (nunca se asigna a un activo equivocado: si se elige activo debe pertenecer a esa infraestructura). La
  clasificación, aceptación y la derivación al correctivo siguen el flujo M7 vigente (Supervisor, planificación y
  autorización técnica). La evidencia se adjunta cuando el ticket entra en atención (regla M7). El flujo QR no cambió.
- **Activos:** el formulario parte de la infraestructura; área, subárea y criticidad se derivan de ella (se muestran al
  elegirla). El proceso se conserva como control de acceso. La ficha muestra criticidad y los tickets del activo.
- **Tareas:** «Nueva tarea» (solo con mantenimientos abiertos o proyectos que se gestionan): se elige mantenimiento o
  proyecto, luego el contenedor autorizado, nombre, responsable con acceso al proceso y fecha prevista. Nunca ambos ni
  ninguno. Ficha de la tarea con avance, reasignación, eliminación lógica, restauración, evidencia e historial; edición de
  nombre y fecha (no completadas ni de mantenimientos cerrados). Listado con búsqueda y filtros de estado, trabajo y
  responsable. El modelo no tiene prioridad ni fecha de inicio: no se añadieron.
- **Mantenimientos:** «Nuevo mantenimiento» muestra primero Preventivo, Correctivo y Predictivo con su descripción (la
  predicción es informativa). El formulario fija el tipo; la periodicidad solo aparece en preventivos. Edición de la
  programación mientras está Programado (no cambia activo, tipo, plan ni responsable). El avance por tareas no cierra.
- **Reportes:** el catálogo se agrupa por categorías con período, filtros, formatos (PDF/XLSX) y acción; incluye la matriz
  anual (XLSX) y tendencias (en pantalla). No se inventaron reportes.

### 9.3 Migración aditiva

`2028_12_02_000001_agregar_infraestructura_tickets`: `tickets.infraestructura_id` nula con FK a `infraestructuras_criticas`
(restrict). Probada solo en SQLite `:memory:`; no se aplicó a bases persistentes. Requiere autorización para aplicarse.

### 9.4 Limitado por reglas o pendiente

- Sin borrado físico de áreas, procesos, infraestructuras, activos, proveedores, usuarios, contratos ni proyectos:
  se desactivan, se dan de baja o cambian de estado. Mantenimientos y tareas tienen eliminación lógica con motivo (no los
  finalizados ni las completadas).
- Proveedores: no hay reactivación (podría eludir la homologación); requiere decisión.
- Ticket → correctivo del nuevo módulo de Mantenimientos: hoy la derivación crea la orden correctiva M5; unificarla con
  M6 requiere aprobación.
- Reportes descargables propios de infraestructuras, activos, mantenimientos (fuera de la matriz), tareas y contratos:
  no existen; se listan como pendientes en la pantalla.
