<x-layouts.cuenta :title="$version->nombre.' · versión '.$version->numero" seccion="Planificación">
    <a class="enlace text-sm" href="{{ route('catalogo.show', $plantilla) }}">Volver a la ficha</a>
    <div class="mb-6 mt-5">
        <p class="font-mono text-sm text-blue-800">{{ $plantilla->codigo }} · versión {{ $version->numero }}</p>
        <h1 class="mt-1 break-words text-3xl font-bold">{{ $version->nombre }}</h1>
        <p class="mt-1 text-xs text-slate-500">Publicada el {{ $version->created_at?->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }} por {{ $version->autor?->name ?? 'cuenta no disponible' }}</p>
    </div>
    @if($version->numero !== $plantilla->versionActual->numero)
        <p class="mb-5 rounded-xl bg-amber-50 p-4 text-sm text-amber-900">Versión histórica de solo lectura. La vigente es la {{ $plantilla->versionActual->numero }}; esta se conserva tal como se publicó.</p>
    @endif
    @include('catalogo.partials.contenido')
</x-layouts.cuenta>
