@php($compacto = $compacto ?? false)
@if($usuario->activo)
    <form method="POST" action="{{ route('usuarios.desactivar', $usuario) }}"
        data-confirmar="¿Desactivar la cuenta de {{ $usuario->name }}? Sus sesiones abiertas dejarán de ser válidas.">
        @csrf @method('PATCH')
        @if($compacto)<x-boton-icono icono="desactivar" tono="peligro" tipo="submit" :etiqueta="'Desactivar a '.$usuario->name" />@else
        <button type="submit" aria-label="Desactivar a {{ $usuario->name }}" @class([
            'cursor-pointer rounded font-medium text-red-700 hover:underline focus-visible:outline-2 focus-visible:outline-red-600',
            'px-2 py-1' => $compacto,
            'min-h-12 bg-red-50 px-5 py-3 text-sm font-semibold hover:bg-red-100 hover:no-underline' => ! $compacto,
        ])>Desactivar{{ $compacto ? '' : ' usuario' }}</button>@endif
    </form>
@else
    <form method="POST" action="{{ route('usuarios.activar', $usuario) }}">
        @csrf @method('PATCH')
        @if($compacto)<x-boton-icono icono="activar" tono="exito" tipo="submit" :etiqueta="'Activar a '.$usuario->name" />@else
        <button type="submit" aria-label="Activar a {{ $usuario->name }}" @class([
            'cursor-pointer rounded font-medium text-teal-800 hover:underline focus-visible:outline-2 focus-visible:outline-teal-600',
            'px-2 py-1' => $compacto,
            'min-h-12 bg-teal-50 px-5 py-3 text-sm font-semibold hover:bg-teal-100 hover:no-underline' => ! $compacto,
        ])>Activar{{ $compacto ? '' : ' usuario' }}</button>@endif
    </form>
@endif
