@props(['valor', 'completa' => false])
@php($valor = max(0, min(100, (int) $valor)))
<div {{ $attributes->class(['flex items-center gap-3']) }}>
    <span class="h-2 min-w-16 flex-1 rounded-full bg-slate-100" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $valor }}" aria-label="Avance">
        <span @class(['block h-2 rounded-full', 'bg-teal-600' => $completa, 'bg-blue-600' => ! $completa]) style="width: {{ $valor }}%"></span>
    </span>
    <span class="w-11 text-right text-xs font-semibold tabular-nums">{{ $valor }} %</span>
</div>
