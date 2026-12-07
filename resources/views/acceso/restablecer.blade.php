<x-layouts.guest title="Restablecer contraseña">
    <p class="mb-3 text-xs font-semibold uppercase tracking-widest text-blue-700">Paso 02 · Nuevo acceso</p>
    <h1 id="titulo" class="text-2xl font-bold tracking-tight">Establecer nueva contraseña</h1>
    <p class="mb-6 mt-2 text-sm leading-6 text-slate-600">Elige una contraseña personal que no utilices en otros servicios.</p>
    <x-avisos mensaje="Revisa los datos señalados e inténtalo de nuevo." />
    <form method="POST" action="{{ route('password.update') }}" class="space-y-5">
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">
        <x-campo name="email" label="Correo electrónico" type="email" :value="$email" autocomplete="username" maxlength="255" required />
        <x-campo name="password" label="Nueva contraseña" type="password" autocomplete="new-password" minlength="12" maxlength="72" required autofocus />
        <x-campo name="password_confirmation" label="Confirmar nueva contraseña" type="password" autocomplete="new-password" minlength="12" maxlength="72" required />
        <p class="rounded-lg bg-blue-50 p-4 text-xs leading-6 text-slate-600">Usa entre 12 y 72 caracteres, con mayúsculas, minúsculas, al menos un número y un símbolo.</p>
        <button class="boton w-full" type="submit">Restablecer contraseña</button>
    </form>
    <a href="{{ route('password.request') }}" class="enlace mt-6 block text-center text-sm">Solicitar un nuevo enlace</a>
    <a href="{{ route('login') }}" class="enlace mt-4 block text-center text-sm">← Volver al inicio de sesión</a>
</x-layouts.guest>
