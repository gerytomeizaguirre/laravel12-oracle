@props(['operacion'])
{{-- M6.4: origen de mantenimiento de la orden. Las órdenes generales de M5 no muestran etiqueta. --}}
@if($operacion->ordenCorrectiva)
    <span {{ $attributes->class('inline-flex rounded-full bg-amber-50 px-2 py-0.5 text-xs font-semibold text-amber-900 ring-1 ring-inset ring-amber-200') }} data-origen="correctivo">Correctivo · {{ mb_strtolower($operacion->ordenCorrectiva->origen->etiqueta()) }}</span>
@elseif($operacion->ocurrenciaPreventiva)
    <span {{ $attributes->class('inline-flex rounded-full bg-indigo-50 px-2 py-0.5 text-xs font-semibold text-indigo-900 ring-1 ring-inset ring-indigo-200') }} data-origen="preventivo">Preventivo programado</span>
@endif
