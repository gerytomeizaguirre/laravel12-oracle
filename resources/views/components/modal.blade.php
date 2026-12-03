{{-- Modal para acciones breves (<dialog> nativo: atrapa el foco, Escape cierra y el foco vuelve al botón que lo abrió).
     Con errores de validación el servidor lo marca con data-abrir-al-cargar para reabrirlo con los mensajes. --}}
@props(['id', 'titulo', 'abrir' => false])
<dialog id="{{ $id }}" aria-labelledby="{{ $id }}-titulo" @if($abrir) data-abrir-al-cargar @endif
    class="m-auto max-h-[calc(100dvh-2rem)] w-[calc(100vw-2rem)] max-w-lg overflow-y-auto rounded-2xl border border-slate-200 p-0 shadow-xl backdrop:bg-slate-900/50">
    <div class="sticky top-0 z-10 flex items-center justify-between gap-3 border-b border-slate-100 bg-white px-5 py-3">
        <h2 id="{{ $id }}-titulo" class="text-base font-semibold">{{ $titulo }}</h2>
        <button type="button" data-cerrar-modal class="inline-flex h-10 w-10 items-center justify-center rounded-lg text-slate-500 hover:bg-slate-100" aria-label="Cerrar">
            <x-icono nombre="cerrar" />
        </button>
    </div>
    <div class="px-5 py-4">{{ $slot }}</div>
</dialog>
