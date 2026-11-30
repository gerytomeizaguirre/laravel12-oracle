@php($esAuditor = auth()->user()->rolDefinido() === \App\Enums\Rol::Auditor)
@php($zona = 'America/Tegucigalpa')
<x-layouts.cuenta :title="$area->nombre" seccion="Organización">
    <p class="mb-4 text-sm text-slate-500">
        <a href="{{ route('areas.index') }}" class="hover:underline">Áreas y departamentos</a> <span class="mx-1" aria-hidden="true">/</span>
        <span class="text-blue-700">{{ $area->nombre }} ({{ $area->codigo }})</span>
    </p>
    <x-avisos />

    <section class="panel mb-6" aria-labelledby="area-nombre">
        <div class="flex flex-wrap items-start justify-between gap-6">
            <div class="flex min-w-0 flex-wrap items-start gap-5">
                <span class="flex h-16 w-16 shrink-0 items-center justify-center rounded-2xl bg-blue-50 font-mono text-sm font-bold text-blue-800" aria-hidden="true">{{ mb_substr(preg_replace('/^AREA-/', '', $area->codigo), 0, 4) }}</span>
                <div class="min-w-0">
                    <div class="flex flex-wrap items-center gap-3">
                        <h1 id="area-nombre" class="break-words text-2xl font-bold tracking-tight">{{ $area->nombre }}</h1>
                        <x-areas.estado :area="$area" />
                    </div>
                    <p class="mt-2 inline-block rounded-md bg-slate-100 px-2 py-0.5 font-mono text-xs font-semibold text-slate-700">CÓD: {{ $area->codigo }}</p>
                    @unless($esAuditor)
                    <p class="mt-3 max-w-2xl break-words text-sm leading-6 text-slate-600">{{ $area->descripcion ?: 'Sin descripción registrada.' }}</p>
                    @endunless
                </div>
            </div>
            <div class="flex flex-wrap items-center gap-3">
                @can('cambiarEstado', $area)
                    @include('areas.partials.boton-estado')
                @endcan
                @can('update', $area)
                    <a href="{{ route('areas.edit', $area) }}" class="boton">Editar datos del área</a>
                @endcan
            </div>
        </div>
    </section>

    @unless($esAuditor)
    <dl class="mb-6 grid gap-4 sm:grid-cols-3">
        <div class="rounded-2xl border border-slate-100 bg-white p-5 shadow-sm">
            <dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Responsable a cargo</dt>
            <dd class="mt-2 text-lg font-semibold">{{ $area->responsable?->name ?? 'Sin responsable' }}</dd>
            @if($area->responsable?->cargo)<dd class="text-sm text-slate-500">{{ $area->responsable->cargo }}</dd>@endif
        </div>
        <div class="rounded-2xl border border-slate-100 bg-white p-5 shadow-sm">
            <dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Integrantes activos</dt>
            <dd class="mt-2 text-3xl font-bold">{{ $area->integrantes_activos_count }}</dd>
        </div>
        <div class="rounded-2xl border border-slate-100 bg-white p-5 shadow-sm">
            <dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Registro</dt>
            <dd class="mt-2 text-sm">{{ $area->created_at?->timezone($zona)->format('d/m/Y') ?? 'Sin dato' }}</dd>
            @if($area->creadoPor)<dd class="text-xs text-slate-500">Por {{ $area->creadoPor->name }}</dd>@endif
        </div>
    </dl>

    {{-- Operador: solo la ficha y los datos generales; no hay integrantes, supervisores ni historial que mostrar. --}}
    @if($integrantes !== null || $historial !== null || $supervisores->isNotEmpty())
    <div class="grid items-start gap-6 xl:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
        <div class="min-w-0 space-y-6">
            @if($integrantes !== null)
                <section class="overflow-hidden rounded-2xl border border-slate-100 bg-white shadow-sm" aria-labelledby="integrantes-titulo">
                    <div class="p-6">
                        <h2 id="integrantes-titulo" class="text-lg font-semibold">Integrantes del área</h2>
                        <p class="mt-1 text-sm text-slate-500">Cuentas cuya área principal es {{ $area->nombre }}. Se asignan desde la ficha de cada usuario.</p>
                    </div>
                    @if($integrantes->isEmpty())
                        <p class="mx-6 mb-6 rounded-xl bg-slate-50 p-6 text-center text-sm text-slate-500">Todavía no hay integrantes asignados.</p>
                    @else
                        <div class="overflow-x-auto">
                            <table class="w-full min-w-[36rem] text-left text-sm">
                                <thead class="bg-blue-50/60 text-xs uppercase tracking-wider text-slate-600">
                                    <tr>
                                        <th scope="col" class="px-6 py-3 font-semibold">Colaborador</th>
                                        @if($verContacto)<th scope="col" class="px-6 py-3 font-semibold">Correo</th>@endif
                                        <th scope="col" class="px-6 py-3 font-semibold">Rol</th>
                                        <th scope="col" class="px-6 py-3 font-semibold">Estado</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-100">
                                    @foreach($integrantes as $integrante)
                                        <tr>
                                            <td class="px-6 py-3">
                                                @can('view', $integrante)
                                                    <a href="{{ route('usuarios.show', $integrante) }}" class="font-semibold hover:text-blue-700 hover:underline">{{ $integrante->name }}</a>
                                                @else
                                                    <span class="font-semibold">{{ $integrante->name }}</span>
                                                @endcan
                                                @if($integrante->cargo)<p class="text-xs text-slate-500">{{ $integrante->cargo }}</p>@endif
                                            </td>
                                            @if($verContacto)<td class="break-all px-6 py-3 text-slate-700">{{ $integrante->email }}</td>@endif
                                            <td class="px-6 py-3"><x-usuarios.rol :usuario="$integrante" /></td>
                                            <td class="px-6 py-3">
                                                @if($integrante->activo)
                                                    <span class="rounded-full bg-teal-100 px-3 py-1 text-xs font-medium text-teal-900">Activo</span>
                                                @else
                                                    <span class="rounded-full bg-slate-200 px-3 py-1 text-xs font-medium text-slate-700">Inactivo</span>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        {{ $integrantes->links('partials.paginacion', ['recurso' => 'integrantes']) }}
                    @endif
                </section>
            @endif

            @if($historial !== null)
                <section class="panel" aria-labelledby="historial-titulo">
                    <h2 id="historial-titulo" class="text-lg font-semibold">Historial de auditoría</h2>
                    <p class="mt-1 text-sm text-slate-500">Últimos cambios administrativos registrados sobre esta área.</p>
                    @if($historial->isEmpty())
                        <p class="mt-6 rounded-xl bg-slate-50 p-6 text-center text-sm text-slate-500">Todavía no hay eventos registrados.</p>
                    @else
                        <ol class="mt-6 space-y-3">
                            @foreach($historial as $evento)
                                <li class="rounded-xl border-l-4 border-blue-600 bg-slate-50 p-4">
                                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                                        <p class="font-semibold">{{ $evento->etiqueta }}</p>
                                        <time datetime="{{ $evento->fecha->toIso8601String() }}" class="text-xs text-slate-500">{{ $evento->fecha->timezone($zona)->format('d/m/Y H:i') }}</time>
                                    </div>
                                    @if($evento->detalle)<p class="mt-1 text-sm text-slate-600">{{ $evento->detalle }}</p>@endif
                                    @if($evento->actor)<p class="mt-1 text-xs text-slate-500">Por {{ $evento->actor }}</p>@endif
                                </li>
                            @endforeach
                        </ol>
                    @endif
                </section>
            @endif
        </div>

        <section id="aprobadores" class="panel min-w-0 scroll-mt-6" aria-labelledby="supervisores-titulo">
            <h2 id="supervisores-titulo" class="text-lg font-semibold">Supervisores a cargo</h2>
            <p class="mt-1 text-xs text-slate-500">«Aprobador técnico» es una designación explícita para decidir autorizaciones de órdenes del área; no es un rol. Nadie aprueba sus propias solicitudes ni las órdenes que supervisa.</p>
            @if($supervisores->isEmpty())
                <p class="mt-4 text-sm text-slate-500">No hay supervisores asignados.</p>
            @else
                <ul class="mt-4 space-y-3">
                    @foreach($supervisores as $supervisor)
                        @php($esAprobador = in_array($supervisor->id, $aprobadores, true))
                        <li class="rounded-xl bg-slate-50 p-3">
                            <div class="flex items-center gap-3">
                                <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-slate-900 text-xs font-bold text-white" aria-hidden="true">{{ $supervisor->iniciales() }}</span>
                                <div class="min-w-0">
                                    <p class="truncate text-sm font-semibold">{{ $supervisor->name }}</p>
                                    <p class="text-xs text-slate-500">{{ $area->responsable_id === $supervisor->id ? 'Responsable' : 'Supervisor' }}{{ $supervisor->cargo ? ' · '.$supervisor->cargo : '' }}</p>
                                    @if($esAprobador)<p class="mt-1 text-xs font-semibold text-teal-800">Aprobador técnico de órdenes</p>@endif
                                </div>
                            </div>
                            @if($gestionaAprobadores && $supervisor->activo)
                                @if($esAprobador)
                                    <form method="POST" action="{{ route('areas.aprobadores.revocar', [$area, $supervisor]) }}" class="mt-3"
                                        data-confirmar="¿Revocar a {{ $supervisor->name }} como aprobador técnico de {{ $area->codigo }}? La designación se conserva en el historial.">
                                        @csrf @method('PATCH')
                                        <button type="submit" class="inline-flex min-h-10 items-center rounded-lg border border-red-200 bg-white px-3 py-2 text-xs font-semibold text-red-800 hover:bg-red-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600">Revocar designación</button>
                                    </form>
                                @else
                                    <form method="POST" action="{{ route('areas.aprobadores.store', $area) }}" class="mt-3"
                                        data-confirmar="¿Designar a {{ $supervisor->name }} como aprobador técnico de órdenes de {{ $area->codigo }}?">
                                        @csrf
                                        <input type="hidden" name="user_id" value="{{ $supervisor->id }}">
                                        <button type="submit" class="inline-flex min-h-10 items-center rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-800 hover:bg-slate-100 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600">Designar aprobador técnico</button>
                                    </form>
                                @endif
                            @endif
                        </li>
                    @endforeach
                </ul>
                @error('user_id')<p class="mt-3 text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
            @endif
        </section>
    </div>
    @endif
    @endunless
</x-layouts.cuenta>
