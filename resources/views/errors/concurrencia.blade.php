<x-layouts.guest title="Operación no completada">
    <h1 id="titulo" class="text-2xl font-bold">La operación no se completó</h1>
    <p class="mt-3 text-sm leading-6 text-slate-600">Otra persona estaba modificando los mismos datos al mismo tiempo y no fue posible terminar esta operación.</p>
    <p class="mt-3 text-sm leading-6 text-slate-600">Actualiza la página y comprueba el estado actual antes de volver a intentarlo: es posible que el cambio ya se haya registrado.</p>
    <a href="{{ $volver }}" class="enlace mt-6 block">Volver a la página anterior</a>
</x-layouts.guest>
