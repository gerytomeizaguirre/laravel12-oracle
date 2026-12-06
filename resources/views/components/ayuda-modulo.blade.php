{{-- Descripción breve de cada módulo en su página principal: para qué sirve y qué se hace en él. Un solo lugar para
     todos los módulos, elegido por la ruta actual; las páginas internas (fichas, formularios) no la muestran. --}}
@php
    $modulos = [
        'dashboard' => ['Panel de control', 'Resumen del día dentro de tu alcance: trabajo pendiente, atrasos y avisos.', [
            'Ver de un vistazo órdenes, mantenimientos y tickets abiertos o atrasados.',
            'Entrar directo a lo que requiere tu atención.']],
        'notificaciones.index' => ['Notificaciones', 'Avisos que el sistema te envía sobre tu trabajo.', [
            'Asignaciones, aprobaciones pendientes, plazos SLA en riesgo y cambios en tus registros.',
            'Marcar avisos como leídos y abrir el registro relacionado.']],
        'operaciones.index' => ['Órdenes de trabajo', 'Cada orden agrupa el trabajo a ejecutar: sus actividades, las tareas de cada actividad y el operador responsable.', [
            'El Supervisor crea la orden, registra sus actividades con las tareas que debe cumplir el operador y la planifica.',
            'Otro Supervisor designado aprueba la autorización técnica; sin ella la orden no inicia.',
            'El operador completa las tareas de cada actividad.',
            'Al terminar: revisión, recepción técnica por un Supervisor independiente y cierre.']],
        'tickets.index' => ['Tickets y correctivos', 'Incidencias reportadas por el personal o desde el QR de un activo, con su prioridad y plazo de atención (SLA).', [
            'Registrar un ticket, clasificarlo y asignarlo.',
            'Abrir un mantenimiento correctivo cuando la falla lo requiere.',
            'Verificar la resolución y recibir la calificación de quien reportó.']],
        'proyectos.index' => ['Proyectos', 'Obras y trabajos mayores con cronograma, contratos y entregables. Cada proyecto tiene una orden de trabajo central.', [
            'Registrar proyectos internos, externos o mixtos.',
            'Planificar hitos y entregables y asignar quién los ejecuta (personal o proveedor).',
            'Ejecutar las tareas del proyecto solo con la orden autorizada y en ejecución.']],
        'mantenimientos.index' => ['Mantenimientos', 'Trabajos preventivos, correctivos y predictivos sobre un activo. Un mantenimiento no depende de una orden de trabajo: avanza a medida que su responsable completa sus tareas.', [
            'Registrar el mantenimiento, su responsable, fecha y, si aplica, el plan del catálogo.',
            'Agregar las tareas que debe cumplir el responsable; la columna «Tareas» muestra cuántas lleva.',
            'Completar el permiso de trabajo cuando el activo lo exige y seguir el plazo SLA de los correctivos.']],
        'planes.index' => ['Planes preventivos', 'Programación periódica de mantenimientos por tiempo o por uso.', [
            'Definir la frecuencia de cada plan y el activo al que aplica.',
            'Generar las ocurrencias programadas sin duplicarlas.']],
        'catalogo.index' => ['Catálogo de actividades', 'Plantillas versionadas de trabajo con sus criterios de verificación.', [
            'Definir actividades estándar y sus criterios.',
            'Indicar en qué procesos, tipos de activo o activos aplican.',
            'Editar crea una versión nueva; lo ya ejecutado conserva su versión.']],
        'activos.index' => ['Activos', 'Equipos individuales con su tipo, proceso, ubicación y estado técnico.', [
            'Registrar activos dentro de una infraestructura y un proceso habilitado para su tipo.',
            'Consultar su historial técnico, documentos y QR.']],
        'tipos-activo.index' => ['Tipos de activo', 'Clasificación de los equipos y en qué procesos puede usarse cada tipo.', [
            'Crear tipos y habilitarlos en los procesos donde se registrarán activos de ese tipo.']],
        'infraestructuras.index' => ['Infraestructuras críticas', 'Instalaciones o sistemas que agrupan activos: plantas, redes, edificios.', [
            'Registrar la infraestructura, su área y criticidad.',
            'Ver los activos que contiene.']],
        'recursos.index' => ['Recursos y reservas', 'Equipos y herramientas compartidos que se reservan por período.', [
            'Reservar un recurso, entregarlo y devolverlo sin solapamientos.',
            'Ver su disponibilidad y el historial de movimientos.']],
        'materiales.index' => ['Materiales', 'Inventario de repuestos e insumos por almacén.', [
            'Registrar entradas, salidas y traslados; controlar lotes y vencimientos.',
            'Ver existencias y alertas de mínimo o vencimiento.']],
        'inspecciones.index' => ['Inspecciones', 'Checklists realizados sobre un activo, incluido el permiso de trabajo antes de un mantenimiento.', [
            'Registrar una inspección con su plantilla y sus respuestas.',
            'Consultar resultados conformes y no conformes.']],
        'plantillas-inspeccion.index' => ['Plantillas de inspección', 'Formularios de checklist por tipo de activo.', [
            'Definir preguntas, valor esperado y si exigen foto.',
            'Marcar una plantilla como permiso de trabajo obligatorio.']],
        'proveedores.index' => ['Proveedores', 'Empresas externas que ejecutan trabajos o suministran.', [
            'Registrar proveedores con su documentación.',
            'Homologarlos para los procesos donde pueden contratarse.']],
        'trabajo-hoy' => ['¿Qué vas a trabajar hoy?', 'Punto de partida del técnico: elige el proceso, la ubicación y el activo para ver su trabajo del día.', [
            'Ver tus tareas, actividades y mantenimientos pendientes.',
            'Ir directo a registrar el trabajo.']],
        'mi-jornada' => ['Mi jornada', 'Registro de tus tiempos de trabajo.', [
            'Iniciar, pausar y cerrar el tiempo dedicado a cada trabajo.']],
        'tareas-trabajo.index' => ['Tareas', 'Tareas concretas de mantenimientos y proyectos, cada una con su responsable y fecha.', [
            'El responsable registra su avance (pendiente, en progreso, completada) con evidencia.',
            'Las tareas de proyecto se vinculan a una actividad de la orden y solo se ejecutan con la orden autorizada.']],
        'cuadrillas.index' => ['Cuadrillas', 'Equipos de técnicos y su disponibilidad.', [
            'Formar cuadrillas, registrar ausencias y ver la carga de trabajo.',
            'Repartir el trabajo del día en el planificador.']],
        'calendario' => ['Calendario', 'Vista por fechas del trabajo programado.', [
            'Ver mantenimientos, actividades y tareas por día y el cronograma Gantt.']],
        'solicitudes-compra.index' => ['Compras', 'Solicitudes y órdenes de compra.', [
            'Solicitar compras, también desde un ticket o mantenimiento.',
            'Cotizar, emitir la orden de compra, recibir y registrar facturas.']],
        'contratos.index' => ['Contratos', 'Contratos de los proyectos con proveedores homologados.', [
            'Registrar el contrato y su documento firmado.',
            'Formalizarlo por un responsable contractual distinto del gestor.']],
        'presupuestos-anuales.index' => ['Presupuestos', 'Presupuesto anual por área y su ejecución.', [
            'Asignar montos, comprometer, registrar gastos y pagos.',
            'Pagar no crea un segundo gasto; el saldo se calcula solo.']],
        'reportes.index' => ['Reportes', 'Informes con filtros, en pantalla y en PDF o XLSX, con los mismos permisos que la consulta.', [
            'Elegir el reporte, el período y los filtros.',
            'Descargar el resultado en PDF o Excel.']],
        'areas.index' => ['Áreas', 'Áreas administrativas de la organización, su responsable y sus supervisores.', [
            'Crear áreas y asignar supervisores.',
            'Designar los aprobadores técnicos del área.']],
        'procesos.index' => ['Procesos y subáreas', 'Líneas de trabajo que controlan el acceso: cada usuario ve solo los procesos asignados.', [
            'Crear procesos y sus subáreas.',
            'Dar o revocar el acceso explícito de cada usuario.']],
        'usuarios.index' => ['Usuarios', 'Cuentas, roles y área de cada persona.', [
            'Dar de alta usuarios y asignar su rol y área.',
            'Activar o desactivar cuentas.']],
        'politicas-sla.index' => ['Plazos de atención (SLA)', 'Horas de respuesta y de resolución por prioridad para tickets y correctivos.', [
            'Registrar plazos; cada cambio crea una versión nueva.']],
        'actividades.index' => ['Actividades', 'Actividades de las órdenes de trabajo con sus tareas y su avance.', [
            'Registrar el avance y las tareas de cada actividad.']],
    ];
    $ruta = request()->route()?->getName();
    $ayuda = $modulos[$ruta] ?? null;
@endphp
@if($ayuda)
    <details class="mb-5 rounded-xl border border-blue-100 bg-blue-50/60 px-4 py-3 text-sm text-slate-700" data-ayuda-modulo="{{ $ruta }}">
        <summary class="cursor-pointer select-none font-medium text-blue-900">¿Para qué sirve «{{ $ayuda[0] }}»? <span class="font-normal text-slate-700">{{ $ayuda[1] }}</span></summary>
        <ul class="mt-2 list-disc space-y-1 pl-5">
            @foreach($ayuda[2] as $punto)<li>{{ $punto }}</li>@endforeach
        </ul>
    </details>
@endif
