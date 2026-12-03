@php
    $editando = $activo->exists;
    $volver = $editando ? route('activos.show', $activo) : route('activos.index');
    $procesoElegido = (string) old('proceso_id', $activo->proceso_id);
    $estadoTecnico = old('estado_tecnico', $activo->estado_tecnico?->value);
    $fecha = old('fecha_puesta_servicio', $activo->fecha_puesta_servicio?->format('Y-m-d'));
@endphp
<x-layouts.cuenta :title="$editando ? 'Editar activo' : 'Registrar activo'" seccion="Activos y equipos">
    <a class="enlace text-sm" href="{{ $volver }}">{{ $editando ? 'Volver a la ficha' : 'Volver al inventario' }}</a>
    <h1 class="titulo-pagina mb-2 mt-5">{{ $editando ? 'Editar activo' : 'Registrar activo' }}</h1>
    <p class="mb-6 text-sm text-slate-600">Elige primero la infraestructura. El proceso de trabajo se conserva para controlar permisos; si hay varios en el área, selecciona el que corresponda.</p>
    <x-avisos />
    @if($procesos->isEmpty())
        <p class="mb-5 rounded-xl bg-amber-50 p-4 text-sm text-amber-900">No hay procesos activos. Activa o crea un proceso antes de registrar activos.</p>
    @endif
    <form method="POST" action="{{ $editando ? route('activos.update', $activo) : route('activos.store') }}" class="space-y-6">
        @csrf
        @if($editando) @method('PUT') @endif
        <section class="panel grid gap-5 sm:grid-cols-2" aria-labelledby="identificacion-titulo">
            <h2 id="identificacion-titulo" class="text-lg font-semibold sm:col-span-2">Identificación y ubicación organizacional</h2>
            @if($editando)
                <div><p class="mb-2 text-sm font-medium">Código permanente</p><p class="campo bg-slate-100 font-mono">{{ $activo->codigo }}</p>
                    @foreach(['codigo', 'activo'] as $fijo)
                        @error($fijo)<p class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                    @endforeach
                </div>
            @else
                <x-campo name="codigo" label="Código o TAG único" maxlength="30" required autocomplete="off" pattern="[A-Za-z0-9]+(-[A-Za-z0-9]+)*" title="Letras, números y guiones intermedios" />
            @endif
            <x-campo name="nombre" label="Nombre" :value="$activo->nombre" maxlength="150" required />

            <div>
                <label for="infraestructura_id" class="mb-2 block text-sm font-medium">Infraestructura crítica</label>
                <select id="infraestructura_id" name="infraestructura_id" class="campo" @unless($editando && ! $activo->infraestructura_id) required @endunless @error('infraestructura_id') aria-invalid="true" aria-describedby="infraestructura_id-error" @enderror>
                    <option value="">{{ $editando && ! $activo->infraestructura_id ? 'Sin infraestructura asignada (registro anterior)' : 'Selecciona la infraestructura del activo' }}</option>
                    @foreach($infraestructuras ?? [] as $infra)
                        <option value="{{ $infra->id }}" data-area="{{ $infra->area_id }}" data-subarea="{{ $infra->subarea_id }}" data-area-nombre="{{ $infra->area?->nombre }}" data-criticidad="{{ $infra->criticidad?->etiqueta() }}" @selected((string) old('infraestructura_id', $activo->infraestructura_id) === (string) $infra->id)>{{ $infra->codigo }} · {{ $infra->nombre }} ({{ $infra->area?->nombre }})</option>
                    @endforeach
                </select>
                @error('infraestructura_id')<p id="infraestructura_id-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                <p class="mt-2 text-xs text-slate-500">El área y la subárea se toman de la infraestructura. Si hay varios procesos en el área, elige el del trabajo.</p>
                @php($infraActual = collect($infraestructuras ?? [])->firstWhere('id', (int) old('infraestructura_id', $activo->infraestructura_id)))
                <p class="mt-2 rounded-lg bg-slate-50 px-3 py-2 text-sm text-slate-700" data-contexto-infraestructura aria-live="polite">
                    Área: <strong data-infra-area>{{ $infraActual?->area?->nombre ?? 'según la infraestructura' }}</strong> ·
                    Criticidad: <strong data-infra-criticidad>{{ $infraActual?->criticidad?->etiqueta() ?? 'según la infraestructura' }}</strong>
                </p>
            </div>
            <div>
                <label for="proceso_id" class="mb-2 block text-sm font-medium">Proceso de trabajo (control de acceso)</label>
                <select id="proceso_id" name="proceso_id" class="campo" required data-filtra-subareas="subarea_id" data-filtra-tipos="tipo_activo_id"
                    @error('proceso_id') aria-invalid="true" aria-describedby="proceso_id-error" @enderror>
                    <option value="">Selecciona un proceso</option>
                    @foreach($procesos as $proceso)
                        <option value="{{ $proceso->id }}" data-area="{{ $proceso->area_id }}" @selected($procesoElegido === (string) $proceso->id)>{{ $proceso->codigo }} · {{ $proceso->nombre }}{{ $proceso->activo ? '' : ' (inactivo; vínculo conservado)' }}</option>
                    @endforeach
                </select>
                @error('proceso_id')<p id="proceso_id-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
            </div>
            <div>
                <label for="subarea_id" class="mb-2 block text-sm font-medium">Subárea (opcional)</label>
                <select id="subarea_id" name="subarea_id" class="campo" @error('subarea_id') aria-invalid="true" aria-describedby="subarea_id-error" @enderror>
                    <option value="">Sin subárea (directamente en el proceso)</option>
                    @foreach($subareas as $subarea)
                        <option value="{{ $subarea->id }}" data-proceso="{{ $subarea->proceso_id }}" @selected((string) old('subarea_id', $activo->subarea_id) === (string) $subarea->id)>{{ $subarea->codigo }} · {{ $subarea->nombre }}{{ $subarea->activo ? '' : ' (inactiva; vínculo conservado)' }}</option>
                    @endforeach
                </select>
                @error('subarea_id')<p id="subarea_id-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                <p class="mt-2 text-xs text-slate-500">Solo se muestran las subáreas del proceso elegido.</p>
            </div>
            <div>
                <label for="tipo_activo_id" class="mb-2 block text-sm font-medium">Tipo de activo</label>
                <select id="tipo_activo_id" name="tipo_activo_id" class="campo" required @error('tipo_activo_id') aria-invalid="true" aria-describedby="tipo_activo_id-error" @enderror>
                    <option value="">Selecciona un tipo</option>
                    @foreach($tipos as $tipo)
                        <option value="{{ $tipo->id }}" data-procesos="{{ $tipo->activo ? $tipo->procesos->pluck('id')->implode(',') : '' }}"
                            @if($editando && (int) $activo->tipo_activo_id === (int) $tipo->id) data-conserva-en="{{ $activo->proceso_id }}" @endif
                            @selected((string) old('tipo_activo_id', $activo->tipo_activo_id) === (string) $tipo->id)>{{ $tipo->codigo }} · {{ $tipo->nombre }}{{ $tipo->activo ? '' : ' (inactivo; vínculo conservado)' }}</option>
                    @endforeach
                </select>
                @error('tipo_activo_id')<p id="tipo_activo_id-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                <p id="tipo_activo_id-sin-opciones" class="mt-2 text-xs text-amber-800" hidden>Selecciona una infraestructura y un proceso de trabajo. Si no aparece ningún tipo, el administrador debe habilitarlo para ese proceso.</p>
            </div>
            <x-campo name="ubicacion" label="Ubicación física (opcional)" :value="$activo->ubicacion" maxlength="200" />
        </section>

        <section class="panel grid gap-5 sm:grid-cols-2" aria-labelledby="tecnica-titulo">
            <h2 id="tecnica-titulo" class="text-lg font-semibold sm:col-span-2">Información técnica</h2>
            <x-campo name="marca" label="Marca (opcional)" :value="$activo->marca" maxlength="100" />
            <x-campo name="modelo" label="Modelo (opcional)" :value="$activo->modelo" maxlength="100" />
            <x-campo name="numero_serie" label="Número de serie (opcional)" :value="$activo->numero_serie" maxlength="100" />
            <x-campo name="fecha_puesta_servicio" type="date" label="Adquisición o puesta en servicio (opcional)" :value="$fecha" :max="now(\App\Models\Operacion::ZONA)->toDateString()" />
            <div>
                <label for="estado_tecnico" class="mb-2 block text-sm font-medium">Estado técnico</label>
                <select id="estado_tecnico" name="estado_tecnico" class="campo" required @error('estado_tecnico') aria-invalid="true" aria-describedby="estado_tecnico-error" @enderror>
                    @foreach(\App\Enums\EstadoTecnico::cases() as $estado)
                        <option value="{{ $estado->value }}" @selected($estadoTecnico === $estado->value)>{{ $estado->etiqueta() }}</option>
                    @endforeach
                </select>
                @error('estado_tecnico')<p id="estado_tecnico-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                <p class="mt-2 text-xs text-slate-500">Condición del equipo. «Averiado» no lo desactiva: podrá recibir un correctivo.</p>
            </div>
            <div>
                <label for="responsable_id" class="mb-2 block text-sm font-medium">Vincular cuenta interna (opcional)</label>
                <select id="responsable_id" name="responsable_id" class="campo" @error('responsable_id') aria-invalid="true" aria-describedby="responsable_id-error" @enderror>
                    <option value="">Sin responsable</option>
                    @foreach($responsables as $responsable)
                        <option value="{{ $responsable->id }}" @selected((string) old('responsable_id', $activo->responsable_id) === (string) $responsable->id)>{{ $responsable->name }}{{ $responsable->activo && $responsable->rol === 'supervisor' ? '' : ' (referencia histórica)' }}</option>
                    @endforeach
                </select>
                @error('responsable_id')<p id="responsable_id-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                <p class="mt-2 text-xs text-slate-500">Supervisores activos. Ser responsable no concede acceso: se requiere acceso explícito al proceso.</p>
            </div>
            <div>
                <x-campo name="responsable_nombre" label="Nombre del responsable externo (opcional)" :value="$activo->responsable_nombre" maxlength="150" placeholder="Ej. Ana Pérez, empresa contratista" />
                <p class="mt-2 text-xs text-slate-500">Escribe un nombre si no tiene cuenta en SIGO. Un nombre externo no concede permisos.</p>
            </div>
            @unless($editando)
                <div>
                    <label for="activo" class="mb-2 block text-sm font-medium">Estado administrativo inicial</label>
                    <select id="activo" name="activo" class="campo" required @error('activo') aria-invalid="true" aria-describedby="activo-error" @enderror>
                        <option value="1" @selected((string) old('activo', '1') === '1')>Activo en el catálogo</option>
                        <option value="0" @selected((string) old('activo', '1') === '0')>Inactivo</option>
                    </select>
                    @error('activo')<p id="activo-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
            @endunless
            @foreach(['descripcion' => ['Descripción (opcional)', 2000, 3], 'especificaciones' => ['Especificaciones técnicas (opcional)', 5000, 6]] as $campo => [$etiqueta, $maximo, $filas])
                <div class="sm:col-span-2">
                    <label for="{{ $campo }}" class="mb-2 block text-sm font-medium">{{ $etiqueta }}</label>
                    <textarea id="{{ $campo }}" name="{{ $campo }}" rows="{{ $filas }}" maxlength="{{ $maximo }}" class="campo" @error($campo) aria-invalid="true" aria-describedby="{{ $campo }}-error" @enderror>{{ old($campo, $activo->$campo) }}</textarea>
                    @error($campo)<p id="{{ $campo }}-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                    @if($campo === 'especificaciones')<p class="mt-2 text-xs text-slate-500">Texto libre: potencia, capacidad, tensión u otros datos de placa. No se copia a la bitácora.</p>@endif
                </div>
            @endforeach
        </section>
        <div class="flex flex-wrap justify-end gap-4"><a class="enlace py-3" href="{{ $volver }}">Cancelar</a><button class="boton" type="submit">{{ $editando ? 'Guardar cambios' : 'Registrar activo' }}</button></div>
    </form>
</x-layouts.cuenta>
