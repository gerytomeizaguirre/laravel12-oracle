@if(session('status'))
    <div role="status" class="mb-6 rounded-xl border border-teal-200 bg-teal-50 p-4 text-sm leading-6 text-teal-900">{{ session('status') }}</div>
@endif
@php($generales = collect(['estado', 'acceso', 'autorizacion', 'recepcion', 'decision', 'tipo'])->map(fn ($clave) => $errors->first($clave))->filter())
@if($generales->isNotEmpty())
    <div role="alert" class="mb-6 rounded-xl border border-red-200 bg-red-50 p-4 text-sm leading-6 text-red-800">
        @foreach($generales as $mensaje)<p>{{ $mensaje }}</p>@endforeach
    </div>
@elseif($errors->any() || $errors->getBag('contrasena')->any())
    <div role="alert" class="mb-6 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800">
        Revisa los campos indicados e inténtalo de nuevo.
    </div>
@endif
