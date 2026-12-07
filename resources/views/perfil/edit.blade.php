<x-layouts.cuenta title="Mi perfil">
    <div class="mb-7 flex flex-wrap items-end justify-between gap-4">
        <div><p class="mb-2 text-sm text-slate-500">Cuenta <span class="mx-1" aria-hidden="true">/</span> <span class="text-blue-700">Mi perfil</span></p><h1 class="titulo-pagina">Mi perfil</h1></div>
        @if($usuario->ultimo_acceso_at)
            <p class="text-xs text-slate-500">Último acceso: {{ $usuario->ultimo_acceso_at->timezone('America/Tegucigalpa')->format('d/m/Y H:i') }} (Honduras)</p>
        @endif
    </div>
    <x-avisos />
    <div class="grid items-start gap-6 xl:grid-cols-[minmax(0,1fr)_minmax(0,2fr)]">
        <section class="overflow-hidden rounded-2xl border border-slate-100 bg-white shadow-sm" aria-label="Resumen de cuenta">
            <div class="h-28 bg-gradient-to-br from-slate-900 to-blue-950"></div>
            <div class="relative -mt-11 px-6 pb-7 text-center">
                <div class="mx-auto mb-4 flex h-22 w-22 items-center justify-center rounded-2xl border-4 border-white bg-blue-100 text-3xl font-bold text-blue-800 shadow-sm" aria-hidden="true">{{ mb_strtoupper(mb_substr($usuario->name, 0, 1)) }}</div>
                <h2 class="break-words text-xl font-bold">{{ $usuario->name }}</h2>
                <p class="mt-2 break-all text-sm text-slate-500">{{ $usuario->email }}</p>
                <div class="mt-5 flex flex-wrap justify-center gap-2 text-xs font-medium">
                    <span class="rounded-full bg-blue-100 px-3 py-2 text-blue-900">{{ $usuario->rolDefinido()->etiqueta() }}</span>
                    <span class="rounded-full bg-teal-100 px-3 py-2 text-teal-900">● Cuenta activa</span>
                </div>
                <dl class="mt-6 space-y-4 rounded-xl bg-slate-50 p-4 text-left text-sm">
                    <div><dt class="text-xs uppercase tracking-wide text-slate-500">Infraestructuras</dt><dd class="mt-1 break-words">{{ $usuario->infraestructuras->isNotEmpty() ? $usuario->infraestructuras->map(fn ($i) => $i->codigo.' · '.$i->nombre)->implode(', ') : 'Sin infraestructuras asignadas' }}</dd></div>
                    <div><dt class="text-xs uppercase tracking-wide text-slate-500">Cargo</dt><dd class="mt-1 break-words">{{ $usuario->cargo ?: 'Sin especificar' }}</dd></div>
                    <div><dt class="text-xs uppercase tracking-wide text-slate-500">Teléfono</dt><dd class="mt-1 break-words">{{ $usuario->telefono ?: 'Sin especificar' }}</dd></div>
                </dl>
                <p class="mt-5 text-xs leading-5 text-slate-500">Tu rol, tus infraestructuras y el estado de tu cuenta son administrados por SIGO.</p>
            </div>
        </section>
        <div class="min-w-0 space-y-6">
            <section class="panel" aria-labelledby="datos-titulo">
                <h2 id="datos-titulo" class="text-lg font-semibold">Información personal</h2>
                <p class="mb-6 mt-1 text-sm leading-6 text-slate-500">Actualiza tus datos de contacto y cargo.</p>
                <form method="POST" action="{{ route('perfil.update') }}" class="grid gap-5 sm:grid-cols-2">
                    @csrf @method('PATCH')
                    <x-campo name="name" label="Nombre completo" :value="$usuario->name" autocomplete="name" maxlength="255" required />
                    <x-campo name="email" label="Correo electrónico" type="email" :value="$usuario->email" autocomplete="email" maxlength="255" required />
                    <x-campo name="telefono" label="Teléfono corporativo" type="tel" :value="$usuario->telefono" autocomplete="tel" maxlength="30" />
                    <x-campo name="cargo" label="Cargo" :value="$usuario->cargo" autocomplete="organization-title" maxlength="120" />
                    <div class="sm:col-span-2">
                        <x-campo name="current_password" id="perfil_current_password" label="Contraseña actual para cambiar el correo" type="password" autocomplete="current-password" />
                        <p class="mt-2 text-xs leading-5 text-slate-500">Solo es obligatoria si cambias tu correo electrónico.</p>
                    </div>
                    <div class="flex justify-end sm:col-span-2"><button class="boton" type="submit">Guardar cambios</button></div>
                </form>
            </section>
            <section class="panel" aria-labelledby="clave-titulo">
                <h2 id="clave-titulo" class="text-lg font-semibold">Cambio de contraseña</h2>
                <p class="mb-6 mt-1 text-sm leading-6 text-slate-500">Protege tu cuenta con una contraseña única.</p>
                <form method="POST" action="{{ route('perfil.password') }}" class="grid gap-5 sm:grid-cols-2">
                    @csrf @method('PUT')
                    <x-campo class="sm:col-span-2" name="current_password" id="clave_current_password" label="Contraseña actual" type="password" bag="contrasena" autocomplete="current-password" required />
                    <x-campo name="password" label="Nueva contraseña" type="password" bag="contrasena" autocomplete="new-password" minlength="12" maxlength="72" required />
                    <x-campo name="password_confirmation" label="Confirmar nueva contraseña" type="password" bag="contrasena" autocomplete="new-password" minlength="12" maxlength="72" required />
                    <p class="text-xs leading-6 text-slate-500 sm:col-span-2">Entre 12 y 72 caracteres, con mayúsculas, minúsculas, número y símbolo. Al cambiarla, las otras sesiones deberán identificarse de nuevo.</p>
                    <div class="flex justify-end sm:col-span-2"><button class="boton" type="submit">Actualizar contraseña</button></div>
                </form>
            </section>
            <section class="panel" aria-labelledby="dos-pasos-titulo">
                <h2 id="dos-pasos-titulo" class="text-lg font-semibold">Verificación en 2 pasos</h2>
                <p class="mt-1 text-sm leading-6 text-slate-500">{{ auth()->user()->tieneDosPasos() ? 'Activa: al iniciar sesión se pide también un código de tu aplicación autenticadora.' : 'Inactiva: agrega un código de tu teléfono además de la contraseña.' }}</p>
                <a class="boton-secundario mt-4" href="{{ route('perfil.dos-pasos') }}">{{ auth()->user()->tieneDosPasos() ? 'Administrar' : 'Activar' }}</a>
            </section>
        </div>
    </div>
</x-layouts.cuenta>
