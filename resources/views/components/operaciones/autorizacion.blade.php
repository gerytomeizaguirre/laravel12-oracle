@props(['estado'])
{{-- M5.3: distintivo del estado de autorización, separado del estado operativo. --}}
<span {{ $attributes->class(['inline-flex items-center gap-1.5 whitespace-nowrap rounded-full px-3 py-1 text-xs font-medium ring-1 ring-inset', $estado->clases()]) }}>
    <span aria-hidden="true">◆</span> {{ $estado->etiqueta() }}
</span>
