<x-layouts.guest title="Verificación en 2 pasos">
    <h1 id="titulo" class="text-2xl font-bold tracking-tight">Verificación en 2 pasos</h1>
    <p class="mb-6 mt-2 text-sm leading-6 text-slate-600">Escribe el código de 6 dígitos de tu aplicación autenticadora. Si no tienes el teléfono, usa uno de tus códigos de recuperación.</p>
    <x-avisos mensaje="No se pudo verificar el código. Revisa los datos señalados e inténtalo de nuevo." />
    <form method="POST" action="{{ route('login.dos-pasos.store') }}" class="space-y-5">
        @csrf
        <x-campo name="codigo" label="Código" autocomplete="one-time-code" inputmode="numeric" maxlength="12" required autofocus />
        <button class="boton w-full" type="submit">Verificar <span class="ml-2" aria-hidden="true">→</span></button>
    </form>
    <form method="POST" action="{{ route('login.dos-pasos.cancelar') }}" class="mt-4 text-center text-sm">
        @csrf <button type="submit" class="enlace">Volver al inicio de sesión</button>
    </form>
</x-layouts.guest>
