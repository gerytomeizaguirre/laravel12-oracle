@php($zona = 'America/Tegucigalpa')
<x-layouts.cuenta :title="$usuario->name" seccion="Administración">
    <p class="mb-4 text-sm text-slate-500">
        <a href="{{ route('usuarios.index') }}" class="hover:underline">Usuarios</a> <span class="mx-1" aria-hidden="true">/</span> <span class="text-blue-700">Detalle de usuario</span>
    </p>
    <x-avisos />

    <section class="panel mb-6" aria-labelledby="usuario-nombre">
        <div class="flex flex-wrap items-start justify-between gap-6">
            <div class="flex min-w-0 flex-wrap items-start gap-5">
                <span class="flex h-20 w-20 shrink-0 items-center justify-center rounded-2xl bg-slate-900 text-2xl font-bold text-white" aria-hidden="true">{{ $usuario->iniciales() }}</span>
                <div class="min-w-0">
                    <div class="flex flex-wrap items-center gap-3">
                        <h1 id="usuario-nombre" class="break-words text-2xl font-bold tracking-tight">{{ $usuario->name }}</h1>
                        <x-usuarios.rol :usuario="$usuario" />
                    </div>
                    <div class="mt-2"><x-usuarios.estado :usuario="$usuario" /></div>
                    <p class="mt-3 break-all text-sm text-slate-600">{{ $usuario->email }}</p>
                    <dl class="mt-3 flex flex-wrap gap-x-6 gap-y-1 text-xs text-slate-500">
                        <div class="flex gap-1"><dt>ID:</dt><dd class="font-semibold text-slate-700">{{ $usuario->id }}</dd></div>
                        <div class="flex gap-1"><dt>Registro:</dt><dd class="font-semibold text-slate-700">{{ $usuario->created_at?->timezone($zona)->format('d/m/Y') ?? 'Sin dato' }}</dd></div>
                        <div class="flex gap-1"><dt>Último acceso:</dt><dd class="font-semibold text-slate-700">{{ $usuario->ultimo_acceso_at?->timezone($zona)->format('d/m/Y H:i') ?? 'Nunca' }}</dd></div>
                        <div class="flex gap-1"><dt>Verificación en 2 pasos:</dt><dd class="font-semibold text-slate-700" data-dos-pasos-usuario>{{ $usuario->tieneDosPasos() ? 'Activa' : 'Inactiva' }}</dd></div>
                    </dl>
                </div>
            </div>
            <div class="flex flex-wrap items-center gap-3">
                @can('enviarAcceso', $usuario)
                    @if($usuario->activo)
                        <form method="POST" action="{{ route('usuarios.enviar-acceso', $usuario) }}">
                            @csrf
                            <button type="submit" class="boton-secundario">
                                {{ $usuario->contrasena_pendiente ? 'Reenviar invitación' : 'Enviar enlace de restablecimiento' }}
                            </button>
                        </form>
                    @endif
                @endcan
                @can('cambiarEstado', $usuario)
                    @include('usuarios.partials.boton-estado')
                @endcan
                @can('administrar', $usuario)
                    <a href="{{ route('usuarios.edit', $usuario) }}" class="boton">Editar usuario</a>
                @endcan
            </div>
        </div>
    </section>
    @if($usuario->tieneDosPasos() || $usuario->dos_pasos_secreto !== null)
        @can('restablecerDosPasos', $usuario)
            <section class="panel mb-6" aria-labelledby="restablecer-dos-pasos">
                <h2 id="restablecer-dos-pasos" class="text-lg font-semibold">Restablecer verificación en 2 pasos</h2>
                <p class="ayuda">Solo si la persona perdió el teléfono y sus códigos de recuperación. Confirma su identidad antes; deberá activarla de nuevo.</p>
                <form method="POST" action="{{ route('usuarios.dos-pasos.restablecer', $usuario) }}" class="mt-3 flex flex-wrap items-end gap-3" novalidate>@csrf
                    <div class="min-w-64 flex-1"><label for="motivo_dos_pasos" class="mb-1 block text-sm font-medium">Motivo</label>
                        <input id="motivo_dos_pasos" name="motivo_dos_pasos" class="campo" maxlength="1000" required @error('motivo_dos_pasos') aria-invalid="true" aria-describedby="motivo_dos_pasos-error" @enderror>
                        @error('motivo_dos_pasos')<p id="motivo_dos_pasos-error" class="error-campo">{{ $message }}</p>@enderror</div>
                    <button type="submit" class="boton-peligro">Restablecer</button>
                </form>
            </section>
        @endcan
    @endif


    <div class="grid items-start gap-6 xl:grid-cols-[minmax(0,1fr)_minmax(0,2fr)]">
        <div class="min-w-0 space-y-6">
            <section class="panel" aria-labelledby="contacto-titulo">
                <h2 id="contacto-titulo" class="text-lg font-semibold">Información de contacto y cuenta</h2>
                <dl class="mt-5 space-y-3 text-sm">
                    @foreach([
                        'Área principal' => $usuario->area
                            ? $usuario->area->etiqueta().($usuario->area->activo ? '' : ' (inactiva)')
                            : 'Sin área principal',
                        'Teléfono' => $usuario->telefono ?: 'Sin especificar',
                        'Cargo' => $usuario->cargo ?: 'Sin especificar',
                        'Creado por' => $usuario->creadoPor?->name ?? 'Sin dato (cuenta no creada desde esta sección)',
                        'Acceso inicial' => $usuario->contrasena_pendiente
                            ? ($usuario->invitacion_enviada_at ? 'Invitación enviada el '.$usuario->invitacion_enviada_at->timezone($zona)->format('d/m/Y H:i').'; pendiente de aceptar' : 'Invitación sin enviar')
                            : 'Contraseña establecida por la persona',
                    ] as $etiqueta => $valor)
                        <div class="rounded-xl bg-slate-50 p-4">
                            <dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $etiqueta }}</dt>
                            <dd class="mt-1 break-words">{{ $valor }}</dd>
                        </div>
                    @endforeach
                </dl>
                @if($usuario->contrasena_pendiente && ! $usuario->activo)
                    <p class="mt-4 text-xs leading-5 text-slate-500">Activa la cuenta para poder enviar la invitación.</p>
                @endif
            </section>

            @if($usuario->rol === App\Enums\Rol::Supervisor->value || $usuario->areasSupervisadas->isNotEmpty())
                <section class="panel" aria-labelledby="supervision-titulo">
                    <h2 id="supervision-titulo" class="text-lg font-semibold">Áreas a cargo</h2>
                    @if($usuario->areasSupervisadas->isEmpty())
                        <p class="mt-2 text-sm text-slate-500">No supervisa ninguna área. Se asignan desde la ficha de cada área.</p>
                    @else
                        <ul class="mt-4 space-y-2 text-sm">
                            @foreach($usuario->areasSupervisadas->sortBy('codigo') as $supervisada)
                                <li class="flex flex-wrap items-center justify-between gap-2 rounded-xl bg-slate-50 p-3">
                                    <a href="{{ route('areas.show', $supervisada) }}" class="enlace">{{ $supervisada->etiqueta() }}</a>
                                    <x-areas.estado :area="$supervisada" />
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </section>
            @endif

            <section class="panel" aria-labelledby="permisos-titulo">
                <h2 id="permisos-titulo" class="text-lg font-semibold">Permisos del rol</h2>
                @if($rol)
                    <p class="mt-1 text-sm leading-6 text-slate-500">{{ $rol->descripcion() }}</p>
                    <ul class="mt-4 space-y-2 text-sm">
                        @foreach($rol->permisos() as $descripcion)
                            <li class="flex gap-2"><span class="text-teal-700" aria-hidden="true">✓</span> {{ $descripcion }}</li>
                        @endforeach
                    </ul>
                    <p class="mt-4 text-xs leading-5 text-slate-500">Se muestran los permisos implementados hasta ahora. Los de los módulos operativos se incorporarán con cada módulo.</p>
                @else
                    <p class="mt-2 text-sm text-red-700">El rol registrado no es válido; la cuenta no tiene permisos.</p>
                @endif
            </section>
        </div>

        <section class="panel min-w-0" aria-labelledby="historial-titulo">
            <h2 id="historial-titulo" class="text-lg font-semibold">Historial de auditoría</h2>
            <p class="mt-1 text-sm text-slate-500">Últimos eventos registrados sobre esta cuenta.</p>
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
    </div>
</x-layouts.cuenta>
