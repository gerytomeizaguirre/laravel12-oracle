@props(['valor'])
<span @class(['inline-flex rounded-full px-2.5 py-0.5 text-xs font-semibold',
    'bg-red-100 text-red-800' => $valor?->value === 'alta', 'bg-amber-100 text-amber-800' => $valor?->value === 'media',
    'bg-emerald-100 text-emerald-800' => $valor?->value === 'baja'])>{{ $valor?->etiqueta() }}</span>
