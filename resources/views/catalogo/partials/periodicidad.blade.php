@php($tipo = $version->periodicidad)
<span @class(['inline-flex rounded-full px-3 py-1 text-xs font-semibold',
    'bg-slate-100 text-slate-700' => $tipo === \App\Enums\Periodicidad::BajoDemanda,
    'bg-blue-50 text-blue-800' => $tipo === \App\Enums\Periodicidad::Tiempo,
    'bg-amber-50 text-amber-900' => $tipo === \App\Enums\Periodicidad::Uso,
    'bg-violet-50 text-violet-800' => $tipo === \App\Enums\Periodicidad::TiempoYUso])>
    {{ $version->descripcionPeriodicidad() }}
</span>
