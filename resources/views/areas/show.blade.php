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

    {{-- Estructura del área: subáreas, infraestructuras críticas y activos, cada una con su alcance de consulta. --}}
    <section class="mb-6" aria-labelledby="estructura-titulo" data-estructura-area>
        <h2 id="estructura-titulo" class="mb-3 text-lg font-semibold">Estructura del área</h2>
        <div class="grid gap-6 lg:grid-cols-3">
            <section class="panel min-w-0" aria-labelledby="subareas-titulo" data-relacion="subareas">
                <h3 id="subareas-titulo" class="flex items-center gap-2 font-semibold"><x-icono nombre="subarea" class="text-marca-700" />Subáreas <span class="etiqueta etiqueta-info">{{ $subareasOrganizacion->count() }}</span></h3>
                @if($subareasOrganizacion->isEmpty())
                    <p class="vacio mt-3">No hay subáreas visibles en esta área.</p>
                @else
                    <ul class="mt-3 divide-y divide-slate-100">
                        @foreach($subareasOrganizacion as $subarea)
                            <li class="py-2"><a class="enlace font-medium" href="{{ route('procesos.subareas.show', [$subarea->proceso, $subarea]) }}">{{ $subarea->nombre }}</a>
                                <span class="block text-xs text-slate-500">{{ $subarea->proceso?->nombre }}{{ $subarea->activo ? '' : ' · Inactiva' }}</span></li>
                        @endforeach
                    </ul>
                @endif
            </section>
            <section class="panel min-w-0" aria-labelledby="infraestructuras-titulo" data-relacion="infraestructuras">
                <h3 id="infraestructuras-titulo" class="flex items-center gap-2 font-semibold"><x-icono nombre="infraestructura" class="text-marca-700" />Infraestructuras críticas <span class="etiqueta etiqueta-info">{{ $infraestructurasOrganizacion->count() }}</span></h3>
                @if($infraestructurasOrganizacion->isEmpty())
                    <p class="vacio mt-3">No hay infraestructuras visibles en esta área.</p>
                @else
                    <ul class="mt-3 divide-y divide-slate-100">
                        @foreach($infraestructurasOrganizacion as $infraestructura)
                            <li class="py-2"><a class="enlace font-medium" href="{{ route('infraestructuras.show', $infraestructura) }}">{{ $infraestructura->nombre }}</a>
                                <span class="block text-xs text-slate-500">{{ $infraestructura->estado->etiqueta() }} · {{ $infraestructura->activos_count }} {{ $infraestructura->activos_count === 1 ? 'activo' : 'activos' }}</span></li>
                        @endforeach
                    </ul>
                @endif
                @can('create', App\Models\InfraestructuraCritica::class)<a class="boton-secundario boton-sm mt-4" href="{{ route('infraestructuras.create', ['area' => $area->id]) }}"><x-icono nombre="mas" class="h-4 w-4" />Registrar infraestructura</a>@endcan
            </section>
            <section class="panel min-w-0" aria-labelledby="activos-area-titulo" data-relacion="activos">
                <h3 id="activos-area-titulo" class="flex items-center gap-2 font-semibold"><x-icono nombre="activo" class="text-marca-700" />Activos relacionados <span class="etiqueta etiqueta-info">{{ $activosTotal }}</span></h3>
                @if($activosOrganizacion->isEmpty())
                    <p class="vacio mt-3">No hay activos visibles en esta área.</p>
                @else
                    <ul class="mt-3 divide-y divide-slate-100">
                        @foreach($activosOrganizacion as $activoArea)
                            <li class="py-2"><a class="enlace font-medium" href="{{ route('activos.show', $activoArea) }}">{{ $activoArea->nombre }}</a>
                                <span class="block text-xs text-slate-500"><span class="font-mono">{{ $activoArea->codigo }}</span> · {{ $activoArea->estado_tecnico->etiqueta() }}{{ $activoArea->activo ? '' : ' · Inactivo' }}{{ $activoArea->infraestructura ? ' · '.$activoArea->infraestructura->nombre : '' }}</span></li>
                        @endforeach
                    </ul>
                    @if($activosTotal > $activosOrganizacion->count())<p class="ayuda mt-2">Se muestran {{ $activosOrganizacion->count() }} de {{ $activosTotal }}. Consulta el resto en <a class="enlace" href="{{ route('activos.index') }}">Activos</a>.</p>@endif
                @endif
            </section>
        </div>
    </section>
    {{-- Operador: solo la ficha y los datos generales; no hay integrantes, supervisores ni historial que mostrar. --}}
    @if($integrantes !== null || $supervisores->isNotEmpty())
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
                            <table class="tabla min-w-[36rem]">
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
                                        <button type="submit" class="boton-secundario boton-sm border-red-200 text-red-800 hover:bg-red-50">Revocar designación</button>
                                    </form>
                                @else
                                    <form method="POST" action="{{ route('areas.aprobadores.store', $area) }}" class="mt-3"
                                        data-confirmar="¿Designar a {{ $supervisor->name }} como aprobador técnico de órdenes de {{ $area->codigo }}?">
                                        @csrf
                                        <input type="hidden" name="user_id" value="{{ $supervisor->id }}">
                                        <button type="submit" class="boton-secundario boton-sm">Designar aprobador técnico</button>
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
