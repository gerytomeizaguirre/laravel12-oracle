<x-layouts.cuenta :title="$proveedor ? 'Editar proveedor' : 'Registrar proveedor'" seccion="Contratación">
    <a class="enlace text-sm" href="{{ route('proveedores.index') }}">Volver a proveedores</a>
    <h1 class="my-5 text-3xl font-bold">{{ $proveedor ? 'Editar proveedor '.$proveedor->codigo : 'Registrar proveedor' }}</h1>
    <form class="panel max-w-3xl space-y-4" method="POST" action="{{ $proveedor ? route('proveedores.update', $proveedor) : route('proveedores.store') }}">
        @csrf @if($proveedor) @method('PUT') <input type="hidden" name="version" value="{{ $proveedor->version }}"> @else <input type="hidden" name="token_envio" value="{{ $tokenEnvio }}"> @endif
        {{-- B-31 (D-06 §2.3): tipo explícito; sin valor por defecto ni deducción a partir del nombre. --}}
        <label class="block text-sm font-medium">Tipo de proveedor<select class="campo mt-1 block w-full" name="tipo" required aria-describedby="tipo-ayuda"><option value="">Selecciona</option>@foreach(App\Enums\TipoProveedor::cases() as $tipo)<option value="{{ $tipo->value }}" @selected((string) old('tipo', $proveedor?->tipo?->value) === $tipo->value)>{{ $tipo->etiqueta() }}</option>@endforeach</select></label>
        <p id="tipo-ayuda" class="text-xs text-slate-500">@if($proveedor && $proveedor->tipo === null)Este proveedor se registró sin tipo: elígelo de forma explícita. @endif El tipo no crea cuentas de acceso al sistema.</p>
        @error('tipo')<p class="text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
        @unless($proveedor)
            <label class="block text-sm font-medium">Área de preparación<select class="campo mt-1 block w-full" name="area_id" required><option value="">Selecciona</option>@foreach($areas as $area)<option value="{{ $area->id }}" @selected(old('area_id') == $area->id)>{{ $area->nombre }}</option>@endforeach</select></label>
            <label class="block text-sm font-medium">Proceso de preparación<select class="campo mt-1 block w-full" name="proceso_id" required><option value="">Selecciona</option>@foreach($procesos as $proceso)<option value="{{ $proceso->id }}" @selected(old('proceso_id') == $proceso->id)>{{ $proceso->nombre }}</option>@endforeach</select></label>
            @error('area_id')<p class="text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
            @error('proceso_id')<p class="text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
        @endunless
        @foreach(['razon_social' => 'Razón social o nombre completo', 'nombre_comercial' => 'Nombre comercial (opcional)', 'identificador_registral' => 'Identificador registral (opcional)', 'contacto_comercial' => 'Contacto comercial', 'correo' => 'Correo electrónico', 'telefono' => 'Teléfono', 'direccion' => 'Dirección (opcional)'] as $campo => $etiqueta)
            <label class="block text-sm font-medium">{{ $etiqueta }}<input class="campo mt-1 block w-full" name="{{ $campo }}" type="{{ $campo === 'correo' ? 'email' : 'text' }}" value="{{ old($campo, $proveedor?->$campo) }}" @required(in_array($campo, ['razon_social','contacto_comercial','correo','telefono']))></label>
            @error($campo)<p class="text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
        @endforeach
        @if($proveedor)<label class="block text-sm font-medium">Motivo del cambio<textarea class="campo mt-1 block w-full" name="motivo" required>{{ old('motivo') }}</textarea></label>@error('motivo')<p class="text-sm text-red-700" role="alert">{{ $message }}</p>@enderror @endif
        @error('version')<p class="text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
        <button class="boton" type="submit">Guardar</button>
    </form>
</x-layouts.cuenta>
