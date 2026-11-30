@php($clases = match ($lectura->estado) {
    \App\Enums\EstadoLectura::Valida => 'bg-green-50 text-green-800',
    \App\Enums\EstadoLectura::EnRevision => 'bg-amber-50 text-amber-900',
    \App\Enums\EstadoLectura::Rechazada => 'bg-red-50 text-red-800',
    \App\Enums\EstadoLectura::Corregida => 'bg-slate-100 text-slate-700',
    \App\Enums\EstadoLectura::Devuelta => 'bg-orange-50 text-orange-900',
})
<span class="inline-block rounded-full px-2 py-1 text-xs font-semibold {{ $clases }}">{{ $lectura->estado->etiqueta() }}</span>
