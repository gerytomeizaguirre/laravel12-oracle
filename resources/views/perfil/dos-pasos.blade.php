<x-layouts.cuenta title="Verificación en 2 pasos" seccion="Perfil">
    <div class="mb-7">
        <p class="antetitulo">Perfil · <a class="enlace" href="{{ route('perfil.edit') }}">Mi perfil</a></p>
        <h1 class="titulo-pagina flex flex-wrap items-center gap-3">Verificación en 2 pasos
            <span @class(['rounded-full px-3 py-1 text-xs font-semibold uppercase', 'bg-teal-100 text-teal-900' => $usuario->tieneDosPasos(), 'bg-slate-100 text-slate-700' => ! $usuario->tieneDosPasos()]) data-estado-dos-pasos>{{ $usuario->tieneDosPasos() ? 'Activa' : 'Inactiva' }}</span></h1>
        <p class="mt-2 text-sm text-slate-500">Además de la contraseña, al iniciar sesión se pide un código de 6 dígitos que genera una aplicación autenticadora en tu teléfono (por ejemplo, Google Authenticator, Microsoft Authenticator o Aegis). Así, una contraseña robada no basta para entrar.@if($obligatoria) <strong>Tu rol la exige.</strong>@endif</p>
    </div>
    <x-avisos />

    @if(session('codigos_recuperacion'))
        <section class="panel mb-6 border-2 border-amber-300 bg-amber-50" aria-labelledby="codigos-titulo" data-codigos-recuperacion>
            <h2 id="codigos-titulo" class="text-lg font-semibold">Guarda tus códigos de recuperación</h2>
            <p class="mt-1 text-sm">Cada código sirve una sola vez si pierdes el teléfono. <strong>No se volverán a mostrar.</strong> Guárdalos en un lugar seguro, fuera del teléfono.</p>
            <ul class="mt-3 grid grid-cols-2 gap-2 font-mono text-base sm:grid-cols-4">@foreach(session('codigos_recuperacion') as $c)<li class="rounded bg-white px-3 py-2 text-center">{{ $c }}</li>@endforeach</ul>
        </section>
    @endif

    @if($usuario->tieneDosPasos())
        <div class="grid gap-6 lg:grid-cols-2">
            <section class="panel" aria-labelledby="regenerar-titulo">
                <h2 id="regenerar-titulo" class="text-lg font-semibold">Códigos de recuperación</h2>
                <p class="ayuda">Te quedan {{ $restantes }} de {{ App\Actions\Seguridad\GestionDosPasos::CODIGOS_RECUPERACION }}. Generar nuevos invalida los anteriores.</p>
                <form method="POST" action="{{ route('perfil.dos-pasos.regenerar') }}" class="mt-4 grid gap-3" novalidate>
                    @csrf
                    <x-campo name="contrasena_actual" id="regenerar-contrasena" type="password" label="Contraseña actual" autocomplete="current-password" required />
                    <x-campo name="codigo" id="regenerar-codigo" label="Código actual de la aplicación" autocomplete="one-time-code" inputmode="numeric" required />
                    <div><button type="submit" class="boton-secundario">Generar códigos nuevos</button></div>
                </form>
            </section>
            <section class="panel" aria-labelledby="desactivar-titulo">
                <h2 id="desactivar-titulo" class="text-lg font-semibold">Desactivar</h2>
                <p class="ayuda">{{ $obligatoria ? 'Tu rol la exige: si la desactivas, tendrás que activarla de nuevo para seguir usando SIGO.' : 'Tu cuenta volverá a pedir solo la contraseña.' }}</p>
                <form method="POST" action="{{ route('perfil.dos-pasos.desactivar') }}" class="mt-4 grid gap-3" novalidate>
                    @csrf
                    <x-campo name="contrasena_actual" id="desactivar-contrasena" type="password" label="Contraseña actual" autocomplete="current-password" required />
                    <x-campo name="codigo" id="desactivar-codigo" label="Código actual o de recuperación" autocomplete="one-time-code" required />
                    <div><button type="submit" class="boton-peligro">Desactivar verificación</button></div>
                </form>
            </section>
        </div>
    @elseif($pendiente)
        <section class="panel" aria-labelledby="activar-titulo">
            <h2 id="activar-titulo" class="text-lg font-semibold">Activar en 2 pasos</h2>
            <ol class="mt-3 grid gap-6 md:grid-cols-2">
                <li>
                    <p class="text-sm font-medium">1. Escanea este código con la aplicación autenticadora</p>
                    <div class="mt-3 inline-block rounded-xl bg-white p-3 shadow-sm" data-qr-dos-pasos>{!! $qr !!}</div>
                    <p class="ayuda mt-2">¿No puedes escanear? Escribe esta clave en la aplicación:</p>
                    <p class="mt-1 break-all font-mono text-sm tracking-wider" data-clave-dos-pasos>{{ trim(chunk_split($secreto, 4, ' ')) }}</p>
                </li>
                <li>
                    <p class="text-sm font-medium">2. Confirma con el código que muestra la aplicación</p>
                    <form method="POST" action="{{ route('perfil.dos-pasos.confirmar') }}" class="mt-3 grid gap-3" novalidate>
                        @csrf
                        <x-campo name="codigo" id="confirmar-codigo" label="Código de 6 dígitos" autocomplete="one-time-code" inputmode="numeric" maxlength="6" required />
                        <x-campo name="contrasena_actual" id="confirmar-contrasena" type="password" label="Contraseña actual" autocomplete="current-password" required />
                        <div><button type="submit" class="boton">Activar</button></div>
                    </form>
                </li>
            </ol>
        </section>
    @else
        <section class="panel" aria-labelledby="iniciar-titulo">
            <h2 id="iniciar-titulo" class="text-lg font-semibold">Proteger mi cuenta</h2>
            <p class="ayuda">Necesitas una aplicación autenticadora instalada en tu teléfono.</p>
            <form method="POST" action="{{ route('perfil.dos-pasos.iniciar') }}" class="mt-4">@csrf<button type="submit" class="boton">Empezar la activación</button></form>
        </section>
    @endif
</x-layouts.cuenta>
