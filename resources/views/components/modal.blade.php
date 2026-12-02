@props(['id', 'titulo', 'abrir' => false])
<dialog id="{{ $id }}" aria-labelledby="{{ $id }}-titulo" @if($abrir) data-abrir-al-cargar @endif
    class="w-full max-w-lg rounded-xl border border-slate-200 p-0 shadow-xl backdrop:bg-slate-900/50">
    <div class="flex items-center justify-between border-b border-slate-100 px-5 py-4">
        <h2 id="{{ $id }}-titulo" class="text-base font-semibold">{{ $titulo }}</h2>
        <button type="button" data-cerrar-modal class="rounded-md px-2 py-1 text-slate-500 hover:bg-slate-100" aria-label="Cerrar">✕</button>
    </div>
    <div class="px-5 py-4">{{ $slot }}</div>
</dialog>
