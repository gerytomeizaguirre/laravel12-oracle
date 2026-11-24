@php($estado = $activo->estado_tecnico)
<span @class(['inline-flex rounded-full px-3 py-1 text-xs font-semibold',
    'bg-teal-50 text-teal-800' => $estado === \App\Enums\EstadoTecnico::Operativo,
    'bg-blue-50 text-blue-800' => $estado === \App\Enums\EstadoTecnico::EnMantenimiento,
    'bg-red-50 text-red-800' => $estado === \App\Enums\EstadoTecnico::Averiado,
    'bg-amber-50 text-amber-900' => $estado === \App\Enums\EstadoTecnico::FueraDeServicio])>{{ $estado->etiqueta() }}</span>
