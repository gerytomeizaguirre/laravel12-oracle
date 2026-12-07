<x-layouts.guest title="Iniciar sesión">
    <h1 id="titulo" class="text-2xl font-bold tracking-tight">Acceso operativo</h1>
    <p class="mb-6 mt-2 text-sm leading-6 text-slate-600">Bienvenido. Inicia sesión para acceder a tu cuenta de SIGO.</p>
    <x-avisos mensaje="No se pudo iniciar sesión. Revisa los datos señalados e inténtalo de nuevo." />
    <form method="POST" action="{{ route('login.store') }}" class="space-y-5">
        @csrf
        <x-campo name="email" label="Correo electrónico" type="email" autocomplete="username" maxlength="255" required autofocus />
        <x-campo name="password" label="Contraseña" type="password" autocomplete="current-password" maxlength="255" required />
        <div class="flex flex-wrap items-center justify-between gap-4 text-sm">
            <label class="flex items-center gap-2 text-slate-600"><input type="checkbox" name="remember" value="1" @checked(old('remember')) class="h-4 w-4 accent-blue-600"> Recordar sesión</label>
            <a href="{{ route('password.request') }}" class="enlace">Recuperar contraseña</a>
        </div>
        <button class="boton w-full" type="submit">Iniciar sesión <span class="ml-2" aria-hidden="true">→</span></button>
    </form>
</x-layouts.guest>
