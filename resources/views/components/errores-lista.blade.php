{{-- Detalle de los errores de reglas de negocio (bolsa por defecto) para acciones enviadas desde modales. --}}
@if($errors->any())
    <ul role="alert" class="-mt-3 mb-6 list-disc rounded-xl border border-red-200 bg-red-50 py-3 pl-8 pr-4 text-sm text-red-800" data-errores-accion>
        @foreach($errors->all() as $mensaje)<li>{{ $mensaje }}</li>@endforeach
    </ul>
@endif
