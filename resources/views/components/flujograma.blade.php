@props(['titulo', 'pasos', 'nota' => null])
{{--
    Flujograma accesible: una lista ordenada de pasos con flechas entre ellos (en columna en el celular). Cada paso es
    [actor, título, detalle opcional]; el actor se colorea según el rol. Una decisión se escribe en el detalle.
--}}
@php
    $colores = [
        'Administrador' => 'bg-violet-100 text-violet-900 border-violet-200',
        'Supervisor' => 'bg-sky-100 text-sky-900 border-sky-200',
        'Supervisor financiero' => 'bg-emerald-100 text-emerald-900 border-emerald-200',
        'Operador' => 'bg-amber-100 text-amber-900 border-amber-200',
        'Auditor' => 'bg-slate-200 text-slate-800 border-slate-300',
        'Sistema' => 'bg-rose-100 text-rose-900 border-rose-200',
        'Cualquier persona' => 'bg-orange-100 text-orange-900 border-orange-200',
    ];
@endphp
<figure {{ $attributes->merge(['class' => 'rounded-2xl border border-slate-200 bg-white p-5']) }} data-flujograma>
    <figcaption class="text-base font-semibold text-slate-900">{{ $titulo }}</figcaption>
    <ol class="mt-4 flex flex-col gap-2 lg:flex-row lg:flex-wrap lg:items-stretch">
        @foreach($pasos as $i => $paso)
            @php([$actor, $tituloPaso, $detalle] = array_pad($paso, 3, null))
            <li class="flex flex-col items-stretch lg:flex-row lg:items-center">
                <div class="flex min-h-full w-full flex-col rounded-xl border border-slate-200 bg-slate-50 p-3 lg:w-48">
                    <span class="self-start rounded-full border px-2 py-0.5 text-xs font-semibold {{ $colores[$actor] ?? $colores['Sistema'] }}">{{ $actor }}</span>
                    <span class="mt-2 text-sm font-semibold text-slate-900"><span class="sr-only">Paso {{ $i + 1 }}: </span>{{ $tituloPaso }}</span>
                    @if($detalle)<span class="mt-1 text-xs text-slate-600">{{ $detalle }}</span>@endif
                </div>
                @unless($loop->last)
                    <span class="py-1 text-center text-lg font-bold text-slate-400 lg:px-1 lg:py-0" aria-hidden="true"><span class="lg:hidden">↓</span><span class="hidden lg:inline">→</span></span>
                @endunless
            </li>
        @endforeach
    </ol>
    @if($nota)<p class="mt-3 text-xs text-slate-600">{{ $nota }}</p>@endif
</figure>
