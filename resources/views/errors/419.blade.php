<x-layouts.guest title="Sesión vencida">
    <h1 id="titulo" class="text-2xl font-bold">Tu sesión ha vencido</h1>
    <p class="mt-3 text-sm leading-6 text-slate-600">Vuelve a abrir el formulario e inténtalo de nuevo.</p>
    <a href="{{ route('login') }}" class="enlace mt-6 block">Volver al inicio de sesión</a>
</x-layouts.guest>
