@props(['estado'])
{{-- Etiqueta de estado de mantenimientos y tareas (Fase 2: estilo común .etiqueta; el texto siempre acompaña al color). --}}
<span @class(['etiqueta',
    'etiqueta-info' => in_array($estado?->value, ['programado', 'aprobado', 'pendiente'], true),
    'etiqueta-aviso' => in_array($estado?->value, ['en_ejecucion', 'en_revision', 'en_progreso', 'reabierta'], true),
    'etiqueta-exito' => in_array($estado?->value, ['finalizado', 'completada'], true),
    'etiqueta-neutra' => $estado?->value === 'cancelado' || ! in_array($estado?->value, ['programado', 'aprobado', 'pendiente', 'en_ejecucion', 'en_revision', 'en_progreso', 'reabierta', 'finalizado', 'completada'], true)])>{{ $estado?->etiqueta() }}</span>
