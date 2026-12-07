<x-layouts.guest title="Recuperar contraseña">
    <p class="mb-3 text-xs font-semibold uppercase tracking-widest text-blue-700">Paso 01 · Recuperar acceso</p>
    <h1 id="titulo" class="text-2xl font-bold tracking-tight">Recuperar contraseña</h1>
    <p class="mb-6 mt-2 text-sm leading-6 text-slate-600">Ingresa el correo asociado a tu cuenta. Te enviaremos un enlace temporal para restablecer tu acceso.</p>
    <x-avisos mensaje="Revisa los datos señalados e inténtalo de nuevo." />
    <form method="POST" action="{{ route('password.email') }}" class="space-y-5">
        @csrf
        <x-campo name="email" label="Correo electrónico" type="email" autocomplete="email" maxlength="255" required autofocus />
        <button class="boton w-full" type="submit">Enviar enlace de recuperación</button>
    </form>
    <a href="{{ route('login') }}" class="enlace mt-7 block text-center text-sm">← Volver al inicio de sesión</a>
</x-layouts.guest>
