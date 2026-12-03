{{-- Acción compacta con icono para filas y tarjetas (Ver, Editar, Eliminar, Desactivar…): <a> si recibe href, <button> si
     no. El texto de la acción se anuncia con aria-label y se muestra al pasar el puntero con title. Los atributos extra
     (data-abrir-modal, form, etc.) se conservan, así las confirmaciones existentes siguen igual. --}}
@props(['icono', 'etiqueta', 'href' => null, 'tipo' => 'button', 'tono' => 'normal', 'deshabilitado' => null])
@php($clases = ['boton-icono', 'boton-icono-peligro' => $tono === 'peligro', 'boton-icono-exito' => $tono === 'exito'])
@if($deshabilitado)
    {{-- Acción que existe pero no aplica a este registro: visible, sin efecto y con el motivo anunciado. --}}
    <span role="button" tabindex="0" aria-disabled="true" title="{{ $etiqueta }}: {{ $deshabilitado }}" aria-label="{{ $etiqueta }} (no disponible: {{ $deshabilitado }})" {{ $attributes->class(['boton-icono cursor-not-allowed opacity-40 hover:bg-white hover:text-slate-600']) }}><x-icono :nombre="$icono" /></span>
@elseif($href)
    <a href="{{ $href }}" title="{{ $etiqueta }}" aria-label="{{ $etiqueta }}" {{ $attributes->class($clases) }}><x-icono :nombre="$icono" /></a>
@else
    <button type="{{ $tipo }}" title="{{ $etiqueta }}" aria-label="{{ $etiqueta }}" {{ $attributes->class($clases) }}><x-icono :nombre="$icono" /></button>
@endif
