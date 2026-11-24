{{-- Pie de cada paso: «Anterior» solo navega (no cambia la selección); el botón envía el paso actual. --}}
<div class="mt-6 flex flex-wrap items-center justify-between gap-4 border-t border-slate-100 pt-5">
    @if($anterior)
        <a class="enlace py-2" href="{{ route('despacho', ['paso' => $anterior]) }}">← Anterior</a>
    @else
        <span class="py-2 text-sm text-slate-400" aria-hidden="true">← Anterior</span>
    @endif
    @isset($enviar)
        <button type="submit" class="boton" data-texto-carga="Consultando…">{{ $enviar }} →</button>
    @endisset
</div>
