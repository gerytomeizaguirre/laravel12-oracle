<x-layouts.cuenta title="Contabilidad · Interno vs externo" seccion="Contabilidad">
    <div class="mb-4"><p class="antetitulo">Contabilidad</p>
        <h1 class="titulo-pagina">Personal interno vs empresa externa</h1>
        <p class="subtitulo">Mantenimientos preventivos cerrados: cuánto cuesta, cuánto tarda y qué calidad tiene hacerlos con personal propio o contratando una empresa, por tipo de activo.</p></div>
    @include('contabilidad.partials.pestanas')
    @include('contabilidad.partials.filtros', ['accion' => route('contabilidad.comparacion'), 'campos' => ['infraestructura', 'tipo_activo', 'activo']])
    <section class="panel" aria-labelledby="comparacion-titulo">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 id="comparacion-titulo" class="text-lg font-semibold">Por tipo de activo</h2>
            <a class="boton-secundario" href="{{ $descarga }}" data-descargar-comparacion><x-icono nombre="descargar" />XLSX</a>
        </div>
        @if($grupos->isEmpty())
            <p class="mt-4 text-sm text-slate-500">Todavía no hay mantenimientos preventivos cerrados con estos filtros.</p>
        @else
            <div class="mt-4 grid gap-4 lg:grid-cols-2">
                @foreach($grupos as $c)@include('contabilidad.partials.comparacion', ['c' => $c])@endforeach
            </div>
        @endif
    </section>
</x-layouts.cuenta>
