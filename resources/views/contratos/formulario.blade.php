<x-layouts.cuenta :title="$contrato ? 'Editar contrato' : 'Registrar contrato'" seccion="Contratación">
    <a class="enlace text-sm" href="{{ $contrato ? route('contratos.show', $contrato) : route('proyectos.show', $proyecto) }}">Volver</a>
    <h1 class="titulo-pagina my-5">{{ $contrato ? 'Editar contrato '.$contrato->codigo : 'Registrar contrato para '.$proyecto->codigo }}</h1>
    <p class="mb-4 text-sm text-slate-600">El valor es referencia contractual. No crea presupuesto, gasto ni pago. La ejecución externa requiere además asignar el contrato a entregables del proyecto (M8.3).</p>
    <form class="panel max-w-3xl space-y-4" method="POST" action="{{ $contrato ? route('contratos.update', $contrato) : route('contratos.store', $proyecto) }}">
        @csrf @if($contrato) @method('PUT')<input type="hidden" name="version" value="{{ $contrato->version }}">@else<input type="hidden" name="token_envio" value="{{ $tokenEnvio }}">@endif
        <label class="block text-sm font-medium">¿El contrato exige garantía?<select class="campo mt-1 block w-full" name="requiere_garantia" required><option value="0" @selected(old('requiere_garantia', $contrato?->requiere_garantia ?? false) == false)>No</option><option value="1" @selected(old('requiere_garantia', $contrato?->requiere_garantia ?? false) == true)>Sí, según el contrato</option></select></label>
        @error('requiere_garantia')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
        @foreach(['referencia' => 'Referencia institucional', 'objeto' => 'Objeto contractual', 'valor' => 'Valor contractual', 'moneda' => 'Moneda ISO', 'fecha_inicio' => 'Inicio de vigencia', 'fecha_vencimiento' => 'Fin de vigencia'] as $campo => $etiqueta)
            <label class="block text-sm font-medium">{{ $etiqueta }}<input class="campo mt-1 block w-full" name="{{ $campo }}" type="{{ str_starts_with($campo, 'fecha_') ? 'date' : ($campo === 'valor' ? 'number' : 'text') }}" @if($campo === 'valor') step="0.01" min="0" @endif value="{{ old($campo, $contrato?->$campo instanceof DateTimeInterface ? $contrato->$campo->format('Y-m-d') : ($contrato?->$campo ?? ($campo === 'moneda' ? config('moneda.predeterminada') : ''))) }}" required></label>
            @error($campo)<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
        @endforeach
        <label class="block text-sm font-medium">Alcance contractual<textarea class="campo mt-1 block w-full" name="alcance" rows="5" required>{{ old('alcance', $contrato?->alcance) }}</textarea></label>@error('alcance')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
        <fieldset><legend class="font-medium">Partes externas</legend><p class="mb-2 text-xs text-slate-500">La parte institucional se identifica mediante el proyecto. Selecciona uno o más proveedores activos.</p>
            @foreach($proveedores as $proveedor)<label class="mb-2 flex gap-2 text-sm"><input type="checkbox" name="proveedor_ids[]" value="{{ $proveedor->id }}" @checked(in_array($proveedor->id, old('proveedor_ids', $contrato?->proveedores->modelKeys() ?? [])))>{{ $proveedor->razon_social }} ({{ $proveedor->codigo }})</label>@endforeach
        </fieldset>@error('proveedor_ids')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
        @if($contrato)<label class="block text-sm font-medium">Motivo de modificación<textarea class="campo mt-1 block w-full" name="motivo" required>{{ old('motivo') }}</textarea></label>@error('motivo')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror @endif
        @error('version')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
        <button class="boton" type="submit">Guardar contrato</button>
    </form>
</x-layouts.cuenta>
