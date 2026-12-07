@php($nombreClase = ($clase ?? 'proveedor') === 'contratista' ? 'contratista' : 'proveedor')
<x-layouts.cuenta :title="($proveedor ? 'Editar ' : 'Registrar ').$nombreClase" :seccion="$nombreClase === 'contratista' ? 'Proyectos' : 'Materiales'">
    <a class="enlace text-sm" href="{{ route('proveedores.index', ['clase' => $nombreClase]) }}">Volver a {{ $nombreClase === 'contratista' ? 'contratistas' : 'proveedores' }}</a>
    <h1 class="titulo-pagina my-5">{{ $proveedor ? 'Editar '.$nombreClase.' '.$proveedor->codigo : 'Registrar '.$nombreClase }}</h1>
    <form class="panel max-w-3xl space-y-4" method="POST" action="{{ $proveedor ? route('proveedores.update', $proveedor) : route('proveedores.store') }}">
        @csrf @if($proveedor) @method('PUT') <input type="hidden" name="version" value="{{ $proveedor->version }}"> @else <input type="hidden" name="token_envio" value="{{ $tokenEnvio }}"> <input type="hidden" name="clase" value="{{ $nombreClase }}"> @endif
        {{-- B-31 (D-06 §2.3): tipo explícito; sin valor por defecto ni deducción a partir del nombre. --}}
        <label class="block text-sm font-medium">Tipo de proveedor<select class="campo mt-1 block w-full" name="tipo" required aria-describedby="tipo-ayuda"><option value="">Selecciona</option>@foreach(App\Enums\TipoProveedor::cases() as $tipo)<option value="{{ $tipo->value }}" @selected((string) old('tipo', $proveedor?->tipo?->value) === $tipo->value)>{{ $tipo->etiqueta() }}</option>@endforeach</select></label>
        <p id="tipo-ayuda" class="text-xs text-slate-500">@if($proveedor && $proveedor->tipo === null)Este proveedor se registró sin tipo: elígelo de forma explícita. @endif El tipo no crea cuentas de acceso al sistema.</p>
        @error('tipo')<p class="text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
        @foreach(['razon_social' => 'Razón social o nombre completo', 'nombre_comercial' => 'Nombre comercial (opcional)', 'identificador_registral' => 'Identificador registral (opcional)', 'contacto_comercial' => 'Contacto comercial', 'correo' => 'Correo electrónico', 'telefono' => 'Teléfono', 'direccion' => 'Dirección (opcional)'] as $campo => $etiqueta)
            <label class="block text-sm font-medium">{{ $etiqueta }}<input class="campo mt-1 block w-full" name="{{ $campo }}" type="{{ $campo === 'correo' ? 'email' : 'text' }}" value="{{ old($campo, $proveedor?->$campo) }}" @required(in_array($campo, ['razon_social','contacto_comercial','correo','telefono']))></label>
            @error($campo)<p class="text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
        @endforeach
        @if($proveedor)<label class="block text-sm font-medium">Motivo del cambio<textarea class="campo mt-1 block w-full" name="motivo" required>{{ old('motivo') }}</textarea></label>@error('motivo')<p class="text-sm text-red-700" role="alert">{{ $message }}</p>@enderror @endif
        @error('version')<p class="text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
        <button class="boton" type="submit">Guardar</button>
    </form>
</x-layouts.cuenta>
