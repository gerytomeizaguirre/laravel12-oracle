<x-layouts.cuenta title="Editar tarea" seccion="Tareas">
    <div class="mb-6"><p class="antetitulo"><a class="enlace" href="{{ route('tareas-trabajo.show', $tarea) }}">Tarea</a></p>
        <h1 class="titulo-pagina">Editar tarea</h1>
        <p class="subtitulo">Puedes corregir el nombre y la fecha prevista. El responsable se cambia con «Reasignar» y el mantenimiento o proyecto no cambia.</p></div>
    <form method="POST" action="{{ route('tareas-trabajo.update', $tarea) }}" class="panel max-w-2xl space-y-5" data-envio-unico novalidate>
        @csrf @method('PUT')
        <x-campo name="descripcion" label="¿Qué hay que hacer?" :value="$tarea->descripcion" maxlength="255" required />
        <x-campo name="fecha_prevista" type="date" label="Fecha prevista" :value="$tarea->fecha_prevista->format('Y-m-d')" required />
        <div class="flex flex-wrap gap-3"><button class="boton" type="submit">Guardar cambios</button><a class="boton-secundario" href="{{ route('tareas-trabajo.show', $tarea) }}">Cancelar</a></div>
    </form>
</x-layouts.cuenta>
