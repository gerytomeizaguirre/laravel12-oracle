{{-- Plan v4: filtros de Contabilidad. $opciones y $filtros vienen del controlador (solo lo que el rol puede ver);
     $periodo (agrupación y fechas) se conserva. $campos limita qué filtros se muestran. --}}
@php($campos ??= ['infraestructura', 'tipo_activo', 'activo', 'tipo_mantenimiento', 'ejecucion', 'empresa'])
<form method="GET" action="{{ $accion }}" class="panel mb-6 grid gap-3 sm:grid-cols-2 lg:grid-cols-4" data-filtros-contabilidad>
    <input type="hidden" name="agrupacion" value="{{ $periodo['agrupacion'] }}">
    <input type="hidden" name="desde" value="{{ $periodo['desde'] }}"><input type="hidden" name="hasta" value="{{ $periodo['hasta'] }}">
    @if(in_array('infraestructura', $campos, true))
        <div><label for="f-infra" class="mb-1 block text-sm font-medium">Vista</label>
            <select id="f-infra" name="infraestructura" class="campo" data-filtro-infraestructura>
                <option value="">General ({{ $opciones['infraestructuras']->count() }} infraestructura{{ $opciones['infraestructuras']->count() === 1 ? '' : 's' }})</option>
                @foreach($opciones['infraestructuras'] as $i)<option value="{{ $i->id }}" @selected($filtros->infraestructuraId === $i->id)>{{ $i->codigo }} · {{ $i->nombre }}</option>@endforeach
            </select></div>
    @endif
    @if(in_array('tipo_activo', $campos, true))
        <div><label for="f-tipo" class="mb-1 block text-sm font-medium">Tipo de activo</label>
            <select id="f-tipo" name="tipo_activo" class="campo"><option value="">Todos</option>
                @foreach($opciones['tipos'] as $t)<option value="{{ $t->id }}" @selected($filtros->tipoActivoId === $t->id)>{{ $t->nombre }}</option>@endforeach
            </select></div>
    @endif
    @if(in_array('activo', $campos, true))
        <div><label for="f-activo" class="mb-1 block text-sm font-medium">Activo</label>
            <select id="f-activo" name="activo" class="campo" data-filtro-activo><option value="">Todos</option>
                @foreach($opciones['activos'] as $a)<option value="{{ $a->id }}" data-infraestructura="{{ $a->infraestructura_id }}" @selected($filtros->activoId === $a->id)>{{ $a->codigo }} · {{ $a->nombre }}</option>@endforeach
            </select></div>
    @endif
    @if(in_array('tipo_mantenimiento', $campos, true))
        <div><label for="f-tipo-m" class="mb-1 block text-sm font-medium">Tipo de mantenimiento</label>
            <select id="f-tipo-m" name="tipo_mantenimiento" class="campo"><option value="">Todos</option>
                @foreach(App\Enums\TipoMantenimiento::cases() as $tm)<option value="{{ $tm->value }}" @selected($filtros->tipoMantenimiento === $tm->value)>{{ $tm->etiqueta() }}</option>@endforeach
            </select></div>
    @endif
    @if(in_array('ejecucion', $campos, true))
        <div><label for="f-ejec" class="mb-1 block text-sm font-medium">Ejecución</label>
            <select id="f-ejec" name="ejecucion" class="campo"><option value="">Interna y externa</option>
                @foreach($opciones['ejecuciones'] as $e)<option value="{{ $e->value }}" @selected($filtros->ejecucion === $e->value)>{{ $e->etiqueta() }}</option>@endforeach
            </select></div>
    @endif
    @if(in_array('persona', $campos, true))
        <div><label for="f-persona" class="mb-1 block text-sm font-medium">Persona</label>
            <select id="f-persona" name="persona" class="campo"><option value="">Todas</option>
                @foreach($opciones['personas'] as $p)<option value="{{ $p->id }}" @selected($filtros->personaId === $p->id)>{{ $p->name }}</option>@endforeach
            </select></div>
    @endif
    @if(in_array('empresa', $campos, true))
        <div><label for="f-empresa" class="mb-1 block text-sm font-medium">Empresa</label>
            <select id="f-empresa" name="empresa" class="campo"><option value="">Todas</option>
                @foreach($opciones['empresas'] as $e)<option value="{{ $e->id }}" @selected($filtros->empresaId === $e->id)>{{ $e->nombre }}</option>@endforeach
            </select></div>
    @endif
    <div class="flex items-end gap-2"><button class="boton" type="submit">Aplicar filtros</button><a class="enlace text-sm" href="{{ $accion }}">Limpiar</a></div>
</form>
