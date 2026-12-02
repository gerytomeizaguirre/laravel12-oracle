<x-layouts.guest title="Reporte enviado">
    <h1 id="titulo" class="text-2xl font-bold tracking-tight">¡Gracias! Reporte recibido</h1>
    <p class="mt-3 text-sm text-slate-600">Equipo: <strong>{{ $activo->codigo }} · {{ $activo->nombre }}</strong></p>
    @if($codigo)<p class="mt-3 text-sm">Código de tu reporte: <strong class="font-mono" data-codigo-reporte>{{ $codigo }}</strong></p>@endif
    <p class="mt-3 text-sm text-slate-600">El personal de mantenimiento lo revisará. No se requiere ninguna otra acción.</p>
</x-layouts.guest>
