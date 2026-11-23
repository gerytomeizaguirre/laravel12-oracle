<x-layouts.guest title="Espera un momento">
    <h1 id="titulo" class="text-2xl font-bold">Demasiados intentos</h1>
    <p class="mt-3 text-sm leading-6 text-slate-600">Por seguridad, espera un minuto antes de volver a intentarlo.</p>
    <a href="{{ route('login') }}" class="enlace mt-6 block">Volver al inicio de sesión</a>
</x-layouts.guest>
