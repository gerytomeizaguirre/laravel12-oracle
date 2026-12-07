@props(['mensaje' => 'No se pudo guardar. Revisa los campos señalados e inténtalo de nuevo.'])
{{-- Mensajes de resultado de la última acción (Fase 2: estilo común con icono y texto; nunca solo color). --}}
@if(session('status'))
    <div role="status" class="alerta alerta-exito"><x-icono nombre="exito" class="mt-0.5" /><p>{{ session('status') }}</p></div>
@endif
@php($generales = collect(['estado', 'acceso', 'autorizacion', 'recepcion', 'decision', 'tipo'])->map(fn ($clave) => $errors->first($clave))->filter())
@if($generales->isNotEmpty())
    <div role="alert" class="alerta alerta-error"><x-icono nombre="alerta" class="mt-0.5" />
        <div>@foreach($generales as $mensaje)<p>{{ $mensaje }}</p>@endforeach</div>
    </div>
@elseif($errors->any() || $errors->getBag('contrasena')->any())
    <div role="alert" class="alerta alerta-error"><x-icono nombre="alerta" class="mt-0.5" />
        <p>{{ $mensaje }}</p>
    </div>
@endif
