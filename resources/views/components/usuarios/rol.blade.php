@props(['usuario'])
@php($rol = $usuario->rolDefinido())
<span @class(['rounded-full px-3 py-1 text-xs font-medium', 'bg-blue-100 text-blue-900' => $rol, 'bg-red-100 text-red-800' => ! $rol])>{{ $rol?->etiqueta() ?? 'Rol no válido' }}</span>
