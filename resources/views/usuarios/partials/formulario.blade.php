@php
    $editando = $usuario->exists;
    $esPropia = $editando && auth()->user()->is($usuario);
    $rolActual = old('rol', $usuario->rol);
    $activoActual = (string) old('activo', $usuario->activo ? '1' : '0');
@endphp
<div class="space-y-6">
    <section class="panel" aria-labelledby="seccion-datos">
        <div class="mb-6 flex items-start gap-3">
            <span class="rounded-md bg-blue-100 px-2 py-1 text-xs font-bold text-blue-800" aria-hidden="true">01</span>
            <div>
                <h2 id="seccion-datos" class="text-lg font-semibold">Información personal y corporativa</h2>
                <p class="mt-1 text-sm text-slate-500">Datos de identificación y contacto del integrante.</p>
            </div>
        </div>
        <div class="grid gap-5 sm:grid-cols-2">
            <x-campo name="name" label="Nombre completo" :value="$usuario->name" autocomplete="off" maxlength="255" required />
            <x-campo name="email" label="Correo electrónico" type="email" :value="$usuario->email" autocomplete="off" maxlength="255" required />
            <x-campo name="telefono" label="Teléfono de contacto (opcional)" type="tel" :value="$usuario->telefono" autocomplete="off" maxlength="30" />
            <x-campo name="cargo" label="Cargo o puesto (opcional)" :value="$usuario->cargo" autocomplete="off" maxlength="120" />
        </div>
    </section>

    <section class="panel" aria-labelledby="seccion-acceso">
        <div class="mb-6 flex items-start gap-3">
            <span class="rounded-md bg-blue-100 px-2 py-1 text-xs font-bold text-blue-800" aria-hidden="true">02</span>
            <div>
                <h2 id="seccion-acceso" class="text-lg font-semibold">Rol, área y estado de la cuenta</h2>
                <p class="mt-1 text-sm text-slate-500">El rol define los permisos en SIGO. El cargo laboral no otorga permisos.</p>
            </div>
        </div>

        <fieldset @error('rol') aria-describedby="rol-error" @enderror>
            <legend class="mb-3 text-sm font-medium">Rol en SIGO</legend>
            <div class="grid gap-3 sm:grid-cols-2">
                @foreach($roles as $opcion)
                    <label class="flex cursor-pointer gap-3 rounded-xl border border-slate-200 bg-slate-50 p-4 transition has-checked:border-blue-600 has-checked:bg-blue-50 has-focus-visible:outline-2 has-focus-visible:outline-blue-600">
                        <input type="radio" name="rol" value="{{ $opcion->value }}" @checked($rolActual === $opcion->value) required class="mt-1 h-4 w-4 accent-blue-700">
                        <span>
                            <span class="block font-semibold">{{ $opcion->etiqueta() }}</span>
                            <span class="mt-1 block text-sm leading-5 text-slate-600">{{ $opcion->descripcion() }}</span>
                        </span>
                    </label>
                @endforeach
            </div>
            @error('rol')<p id="rol-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
            @if($esPropia)
                <p class="mt-2 text-xs leading-5 text-slate-500">Si dejas de ser administrador perderás el acceso a esta sección. SIGO siempre conserva al menos un administrador activo.</p>
            @endif
        </fieldset>

        <div class="mt-6">
            <label for="area_id" class="mb-2 block text-sm font-medium">Área principal</label>
            <select id="area_id" name="area_id" class="campo sm:max-w-md" aria-describedby="area_id-ayuda @error('area_id') area_id-error @enderror"
                @error('area_id') aria-invalid="true" @enderror>
                <option value="">Sin área principal</option>
                @foreach($areas as $opcion)
                    <option value="{{ $opcion->id }}" @selected((string) old('area_id', $usuario->area_id) === (string) $opcion->id)>
                        {{ $opcion->etiqueta() }}{{ $opcion->activo ? '' : ' (inactiva)' }}
                    </option>
                @endforeach
            </select>
            <p id="area_id-ayuda" class="mt-2 text-xs leading-5 text-slate-500">Obligatoria para Operador; opcional para los demás roles. Las áreas a cargo de un supervisor se asignan desde la ficha del área.</p>
            @error('area_id')<p id="area_id-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
            @if($areas->isEmpty())
                <p class="mt-2 text-sm text-amber-800">No hay áreas activas. @can('create', App\Models\Area::class)<a href="{{ route('areas.create') }}" class="enlace">Registra un área</a> antes de crear operadores.@endcan</p>
            @endif
        </div>

        <fieldset class="mt-6 rounded-xl bg-slate-50 p-4" @error('activo') aria-describedby="activo-error" @enderror>
            <legend class="sr-only">Estado de la cuenta</legend>
            <p class="text-sm font-medium" aria-hidden="true">Estado de la cuenta</p>
            @if($esPropia)
                <input type="hidden" name="activo" value="1">
                <p class="mt-2 text-sm text-slate-600">Tu cuenta está activa. No puedes desactivar tu propia cuenta.</p>
            @else
                <p class="mt-1 text-xs leading-5 text-slate-500">Una cuenta inactiva no puede iniciar sesión y sus sesiones abiertas se cierran.</p>
                <div class="mt-3 flex flex-wrap gap-3">
                    @foreach(['1' => 'Activa', '0' => 'Inactiva'] as $valor => $texto)
                        <label class="flex cursor-pointer items-center gap-2 rounded-lg border border-slate-200 bg-white px-4 py-3 text-sm has-checked:border-blue-600 has-checked:bg-blue-50 has-focus-visible:outline-2 has-focus-visible:outline-blue-600">
                            <input type="radio" name="activo" value="{{ $valor }}" @checked($activoActual === (string) $valor) required class="h-4 w-4 accent-blue-700"> {{ $texto }}
                        </label>
                    @endforeach
                </div>
            @endif
            @error('activo')<p id="activo-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
        </fieldset>
    </section>

    @unless($editando)
        <section class="rounded-2xl border border-blue-100 bg-blue-50 p-6 text-sm leading-6 text-slate-700" aria-labelledby="seccion-invitacion">
            <h2 id="seccion-invitacion" class="font-semibold text-slate-900">Acceso inicial mediante invitación</h2>
            <p class="mt-1">No se define ni se envía ninguna contraseña. Si la cuenta queda activa, SIGO enviará al correo indicado un enlace de un solo uso, válido por {{ intdiv((int) config('auth.passwords.invitaciones.expire'), 60) }} horas, para que la persona establezca su propia contraseña.</p>
        </section>
    @endunless

    <div class="flex flex-wrap items-center justify-end gap-4">
        <a href="{{ $editando ? route('usuarios.show', $usuario) : route('usuarios.index') }}" class="enlace text-sm">Cancelar</a>
        <button type="submit" class="boton">{{ $editando ? 'Guardar cambios' : 'Registrar usuario' }}</button>
    </div>
</div>
