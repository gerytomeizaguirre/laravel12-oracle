{{-- Descripción breve de cada módulo en su página principal: para qué sirve y qué se hace en él. Un solo lugar para
     todos los módulos, elegido por la ruta actual; las páginas internas (fichas, formularios) no la muestran. --}}
@php
    $modulos = [
        'dashboard' => ['Panel de control', 'Resumen del día dentro de tu alcance: trabajo pendiente, atrasos y avisos.', [
            'Ver de un vistazo mantenimientos, tareas y tickets abiertos o atrasados.',
            'Entrar directo a lo que requiere tu atención.']],
        'notificaciones.index' => ['Notificaciones', 'Avisos que el sistema te envía sobre tu trabajo.', [
            'Asignaciones, aprobaciones pendientes, plazos SLA en riesgo y cambios en tus registros.',
            'Marcar avisos como leídos y abrir el registro relacionado.']],
        'tickets.index' => ['Tickets y correctivos', 'Incidencias reportadas por el personal o desde el QR de un activo, con su prioridad y plazo de atención (SLA).', [
            'Registrar un ticket, clasificarlo y asignarlo.',
            'Abrir un mantenimiento correctivo cuando la falla lo requiere.',
            'Verificar la resolución y recibir la calificación de quien reportó.']],
        'mantenimientos.index' => ['Mantenimientos', 'Trabajos preventivos, correctivos y predictivos sobre un activo. Un mantenimiento no depende de una orden de trabajo: avanza a medida que su responsable completa sus tareas.', [
            'Registrar el mantenimiento, su responsable, fecha y, si aplica, el plan del catálogo.',
            'Agregar las tareas que debe cumplir el responsable; la columna «Tareas» muestra cuántas lleva.',
            'Completar el permiso de trabajo cuando el activo lo exige y seguir el plazo SLA de los correctivos.']],
        'activos.index' => ['Activos', 'Equipos individuales con su tipo, proceso, ubicación y estado técnico.', [
            'Alta de activos dentro de una infraestructura, con su tipo.',
            'Consultar su historial técnico, documentos y QR.']],
        'tipos-activo.index' => ['Tipos de activo', 'Clasificación de los equipos y en qué procesos puede usarse cada tipo.', [
            'Crear tipos y habilitarlos en los procesos donde se registrarán activos de ese tipo.']],
        'infraestructuras.index' => ['Infraestructuras críticas', 'Instalaciones o sistemas que agrupan activos: plantas, redes, edificios.', [
            'Alta de la infraestructura con su criticidad.',
            'Ver los activos que contiene.']],
        'materiales.index' => ['Materiales', 'Inventario de repuestos e insumos por almacén.', [
            'Registrar entradas, salidas y traslados; controlar lotes y vencimientos.',
            'Ver existencias y alertas de mínimo o vencimiento.']],
        'proveedores.index' => ['Proveedores', 'Empresas externas que ejecutan trabajos o suministran.', [
            'Registro único de proveedores y contratistas, común a toda la institución.',
            'Adjuntar su documentación y desactivarlos sin perder su historial.']],
        'trabajo-hoy' => ['Tareas por ejecutar', 'Las tareas que te tocan: las de hoy, las atrasadas y las próximas, con el mantenimiento o proyecto al que pertenecen.', [
            'Ver qué hacer hoy y qué está atrasado.',
            'Ir directo a registrar el avance de cada tarea.']],
        'mi-jornada' => ['Mi jornada', 'Registro de tus tiempos de trabajo.', [
            'Iniciar, pausar y cerrar el tiempo dedicado a cada trabajo.']],
        'tareas-trabajo.index' => ['Tareas', 'Tareas concretas de mantenimientos y proyectos, cada una con su responsable y fecha.', [
            'El responsable registra su avance (pendiente, en progreso, completada) con evidencia.',
            'Las tareas de proyecto se vinculan a una actividad de la orden y solo se ejecutan con la orden autorizada.']],
        'solicitudes-compra.index' => ['Compras', 'Solicitudes y órdenes de compra.', [
            'El operador solicita compras desde su ticket o mantenimiento; las autoriza el Supervisor.',
            'Cotizar, emitir la orden de compra, recibir y registrar facturas.']],
        'presupuestos-anuales.index' => ['Presupuestos', 'Presupuesto anual por infraestructura y su ejecución.', [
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
