{{--
    Guía de uso por rol (ajuste del asesor): cada rol tiene su sección con lo que hace, dónde está en el menú y los
    flujogramas de los procesos en los que participa. Se abre primero la del rol de quien la consulta.
--}}
@php
    $u = auth()->user();
    $miRol = match (true) {
        $u->rolDefinido() === App\Enums\Rol::Supervisor && $u->supervisor_financiero => 'financiero',
        default => $u->rolDefinido()?->value ?? 'operador',
    };

    $flujos = [
        'correctivo' => ['Falla y mantenimiento correctivo', [
            ['Cualquier persona', 'Reporta la falla', 'Escaneando el QR del activo (sin iniciar sesión) o con un ticket en Tickets.'],
            ['Supervisor', 'Evalúa el reporte', 'Lo acepta, lo rechaza o lo marca como duplicado (Tickets → Reportes por QR).'],
            ['Supervisor', 'Crea el correctivo', 'Elige al responsable y la fecha; agrega las tareas.'],
            ['Operador', 'Ejecuta las tareas', 'Registra avance, evidencias, materiales usados y tiempo (Mi jornada).'],
            ['Operador', 'Envía a revisión', 'Cuando todas sus tareas están completas.'],
            ['Supervisor', 'Revisa la calidad', 'Con la lista de verificación. Si no cumple, vuelve a ejecución con observaciones.'],
            ['Supervisor', 'Cierra', 'El ticket queda resuelto y el reporte QR, verificado.'],
        ], 'Nadie aprueba su propio trabajo: quien ejecuta no revisa.'],
        'preventivo' => ['Mantenimiento preventivo', [
            ['Supervisor', 'Programa', 'Activo, periodicidad, fecha, responsable y tareas (Mantenimientos → Nuevo).'],
            ['Supervisor', 'Aprueba', 'El mantenimiento queda listo para ejecutarse.'],
            ['Operador', 'Ejecuta', 'Lo ve en Tareas → Por ejecutar; registra avance y tiempo.'],
            ['Supervisor', 'Revisa y cierra', 'Con la lista de verificación; si no cumple, vuelve a ejecución.'],
        ]],
        'predictivo' => ['Mantenimiento predictivo', [
            ['Operador', 'Registra lecturas', 'De los medidores del activo (temperatura, horas de uso, etc.).'],
            ['Sistema', 'Analiza la tendencia', 'Regresión lineal en Python, todos los días a las 06:00 o con «Evaluar ahora».'],
            ['Sistema', 'Abre un aviso de riesgo', 'Si estima que se alcanzará el umbral: fecha estimada y confianza.'],
            ['Supervisor', 'Decide', 'Programa un mantenimiento predictivo o descarta el aviso con motivo (Riesgo predictivo).'],
        ], 'La ficha de cada activo también estima la próxima falla a partir de sus correctivos anteriores.'],
        'materiales' => ['Materiales para una tarea', [
            ['Operador', 'Pide materiales', 'Desde su tarea, con lo que hay en el inventario de la infraestructura.'],
            ['Supervisor', 'Autoriza y entrega', 'Total o parcialmente (Solicitudes de materiales).'],
            ['Operador', 'Registra lo consumido', 'Lo que sobra se devuelve al inventario.'],
        ], 'Si no hay existencia: el Supervisor pide una transferencia a otra infraestructura o el operador solicita una compra.'],
        'compra' => ['Compra', [
            ['Operador', 'Solicita la compra', 'Para un mantenimiento o ticket (Compras → Nueva solicitud).'],
            ['Supervisor', 'Decide', 'Aprueba, devuelve para corregir o rechaza.'],
            ['Supervisor', 'Emite la orden', 'Con el proveedor y los precios; se compromete el presupuesto.'],
            ['Supervisor', 'Recibe', 'Puede ser en partes; lo recibido entra al inventario y se registra el gasto.'],
            ['Supervisor', 'Registra la factura', 'En la orden de compra.'],
            ['Supervisor financiero', 'Confirma el pago', 'Siempre una persona distinta de quien registró la factura.'],
        ]],
        'presupuesto' => ['Presupuesto anual', [
            ['Supervisor financiero', 'Crea el presupuesto', 'Del año, con su moneda y monto institucional (Presupuesto).'],
            ['Supervisor financiero', 'Lo distribuye', 'Asigna un monto a cada infraestructura.'],
            ['Supervisor', 'Consume y consulta', 'Las compras comprometen y gastan; ve el estado de cuenta de la suya.'],
            ['Supervisor financiero', 'Reasigna y cierra', 'Mueve saldo entre infraestructuras; al cierre, lo que sobra vuelve al presupuesto institucional.'],
        ]],
        'proyecto' => ['Proyecto de infraestructura', [
            ['Administrador', 'Crea el proyecto', 'Para una infraestructura nueva. Dentro de una existente lo crea su Supervisor.'],
            ['Administrador', 'Asigna y contrata', 'Supervisor del proyecto y, si es externo o mixto, contratista y contrato.'],
            ['Supervisor', 'Organiza las tareas', 'Indica quién hace cada una: personal propio o contratista.'],
            ['Operador', 'Ejecuta', 'Registra avance y tiempo de sus tareas.'],
            ['Administrador', 'Recibe el proyecto', 'Al cerrarlo se crean la infraestructura nueva y sus activos.'],
        ]],
        'organizacion' => ['Puesta en marcha', [
            ['Administrador', 'Crea los usuarios', 'Con su rol (Usuarios); cada persona recibe una invitación.'],
            ['Administrador', 'Crea las infraestructuras', 'Y designa a su Supervisor responsable (Infraestructuras críticas).'],
            ['Administrador', 'Asigna operadores', 'Un operador puede trabajar en varias infraestructuras (Responsables y sustituciones).'],
            ['Administrador', 'Registra los activos', 'Con su tipo e infraestructura; genera el QR para reportar fallas.'],
            ['Supervisor financiero', 'Carga el presupuesto', 'Y lo distribuye entre las infraestructuras.'],
        ], 'Si un Supervisor se ausenta, el Administrador designa un sustituto con fechas y motivo; al vencer, el cargo vuelve solo al titular.'],
    ];

    $roles = [
        'administrador' => ['Administrador', 'Organiza el sistema: usuarios, infraestructuras y sus responsables, operadores, activos, sustituciones y proyectos de infraestructura nueva. No ve importes.',
            ['Usuarios', 'Infraestructuras críticas', 'Activos', 'Responsables y sustituciones', 'Proyectos de infraestructura', 'Reportes'],
            ['organizacion', 'proyecto', 'correctivo']],
        'supervisor' => ['Supervisor de infraestructura', 'Responde por su infraestructura: planifica y aprueba los mantenimientos, atiende los tickets y reportes por QR, autoriza materiales y compras, revisa la calidad y cierra.',
            ['Panel de control', 'Mantenimientos', 'Tickets', 'Riesgo predictivo', 'Tareas', 'Inventario', 'Solicitudes de materiales', 'Compras', 'Presupuesto', 'Reportes'],
            ['correctivo', 'preventivo', 'predictivo', 'materiales', 'compra', 'proyecto']],
        'financiero' => ['Supervisor financiero', 'Administra el dinero: crea y distribuye el presupuesto anual, reasigna saldos, confirma los pagos de las compras y cierra el ejercicio. No tiene infraestructura a cargo.',
            ['Presupuesto', 'Compras', 'Proveedores y contratistas', 'Reportes'],
            ['presupuesto', 'compra']],
        'operador' => ['Operador', 'Ejecuta el trabajo en las infraestructuras que le asignaron: sus tareas, el avance, las evidencias, los materiales y el tiempo. Reporta fallas y pide materiales y compras.',
            ['Tareas', 'Mi jornada', 'Tickets', 'Solicitudes de materiales', 'Compras'],
            ['correctivo', 'preventivo', 'predictivo', 'materiales', 'compra']],
        'auditor' => ['Auditor', 'Consulta todo el sistema en todas las infraestructuras, sin modificar nada: mantenimientos, tickets, inventario, compras, presupuesto, auditoría y reportes.',
            ['Panel de control', 'Mantenimientos', 'Tickets', 'Presupuesto', 'Reportes', 'Responsables y sustituciones'],
            ['correctivo', 'compra', 'presupuesto']],
    ];
    $orden = array_merge([$miRol], array_values(array_diff(array_keys($roles), [$miRol])));
@endphp
<x-layouts.cuenta title="Guía de uso" seccion="Guía de uso">
    <div class="encabezado-pagina">
        <div>
            <h1 class="titulo-pagina">Guía de uso</h1>
            <p class="subtitulo">SIGO organiza el trabajo alrededor de cada infraestructura crítica: su Supervisor, sus operadores, sus activos, su presupuesto, su inventario y su historial de mantenimiento. Abajo está lo que hace cada rol, con los pasos de cada proceso.</p>
        </div>
    </div>

    <nav class="mb-6 flex flex-wrap gap-2" aria-label="Roles" data-guia-roles>
        @foreach($orden as $clave)
            <a href="#rol-{{ $clave }}" @class(['rounded-full border px-4 py-1.5 text-sm font-semibold', 'border-sky-700 bg-sky-50 text-sky-900' => $clave === $miRol, 'border-slate-300 text-slate-700 hover:border-sky-400' => $clave !== $miRol])>
                {{ $roles[$clave][0] }}@if($clave === $miRol)<span> · tu rol</span>@endif
            </a>
        @endforeach
    </nav>

    <div class="space-y-4">
        @foreach($orden as $clave)
            @php([$nombre, $resumen, $menu, $procesos] = $roles[$clave])
            <details id="rol-{{ $clave }}" class="panel group" @if($clave === $miRol) open @endif data-guia-rol="{{ $clave }}">
                <summary class="cursor-pointer list-none">
                    <span class="flex items-center justify-between gap-3">
                        <span class="text-lg font-semibold">{{ $nombre }}@if($clave === $miRol)<span class="ml-2 rounded-full bg-sky-100 px-2 py-0.5 text-xs font-semibold text-sky-900">Tu rol</span>@endif</span>
                        <span class="text-sm text-sky-800 group-open:hidden">Ver</span><span class="hidden text-sm text-sky-800 group-open:inline">Ocultar</span>
                    </span>
                    <span class="mt-1 block text-sm text-slate-600">{{ $resumen }}</span>
                </summary>
                <div class="mt-4 space-y-4">
                    <p class="text-sm"><span class="font-semibold">En el menú:</span> {{ implode(' · ', $menu) }}</p>
                    @foreach($procesos as $proceso)
                        @php([$titulo, $pasos, $nota] = array_pad($flujos[$proceso], 3, null))
                        <x-flujograma :titulo="$titulo" :pasos="$pasos" :nota="$nota" />
                    @endforeach
                </div>
            </details>
        @endforeach
    </div>

    <section class="panel mt-6" aria-labelledby="guia-colores">
        <h2 id="guia-colores" class="text-base font-semibold">Cómo leer los flujogramas</h2>
        <p class="mt-1 text-sm text-slate-600">Cada recuadro es un paso, en orden; la etiqueta de color dice quién lo hace. En el celular los pasos se leen de arriba hacia abajo.</p>
        <p class="mt-2 flex flex-wrap gap-2 text-xs">
            @foreach(['Administrador' => 'bg-violet-100 text-violet-900', 'Supervisor' => 'bg-sky-100 text-sky-900', 'Supervisor financiero' => 'bg-emerald-100 text-emerald-900', 'Operador' => 'bg-amber-100 text-amber-900', 'Sistema' => 'bg-rose-100 text-rose-900', 'Cualquier persona' => 'bg-orange-100 text-orange-900'] as $actor => $clase)
                <span class="rounded-full px-2 py-0.5 font-semibold {{ $clase }}">{{ $actor }}</span>
            @endforeach
        </p>
    </section>
</x-layouts.cuenta>
