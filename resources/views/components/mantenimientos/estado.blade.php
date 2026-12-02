@props(['estado'])
<span @class(['inline-flex rounded-full px-2.5 py-0.5 text-xs font-semibold',
    'bg-sky-100 text-sky-800' => in_array($estado?->value, ['programado', 'pendiente'], true),
    'bg-amber-100 text-amber-800' => in_array($estado?->value, ['en_ejecucion', 'en_progreso'], true),
    'bg-emerald-100 text-emerald-800' => in_array($estado?->value, ['finalizado', 'completada'], true),
    'bg-slate-200 text-slate-700' => $estado?->value === 'cancelado'])>{{ $estado?->etiqueta() }}</span>
