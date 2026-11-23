<x-layouts.guest title="Acceso no permitido">
    <h1 id="titulo" class="text-2xl font-bold">Acceso no permitido</h1>
    <p class="mt-3 text-sm leading-6 text-slate-600">Tu cuenta no tiene permiso para realizar esta acción.</p>
    <a href="{{ route('perfil.edit') }}" class="enlace mt-6 block">Volver a mi perfil</a>
</x-layouts.guest>
