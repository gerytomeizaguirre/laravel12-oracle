{{-- Acción compacta con icono para filas y tarjetas (Ver, Editar, Eliminar, Desactivar…): <a> si recibe href, <button> si
     no. El texto de la acción se anuncia con aria-label y se muestra al pasar el puntero con title. Los atributos extra
     (data-abrir-modal, form, etc.) se conservan, así las confirmaciones existentes siguen igual. --}}
@props(['icono', 'etiqueta', 'href' => null, 'tipo' => 'button', 'tono' => 'normal'])
@php($clases = ['boton-icono', 'boton-icono-peligro' => $tono === 'peligro', 'boton-icono-exito' => $tono === 'exito'])
@if($href)
    <a href="{{ $href }}" title="{{ $etiqueta }}" aria-label="{{ $etiqueta }}" {{ $attributes->class($clases) }}><x-icono :nombre="$icono" /></a>
@else
    <button type="{{ $tipo }}" title="{{ $etiqueta }}" aria-label="{{ $etiqueta }}" {{ $attributes->class($clases) }}><x-icono :nombre="$icono" /></button>
@endif
