@php
    $z = App\Models\Operacion::ZONA;
    $f = fn ($c) => $c ? Carbon\Carbon::parse($c)->timezone($z)->format('d/m/Y H:i') : '—';
    $d = fn ($c) => $c ? Carbon\Carbon::parse($c)->format('d/m/Y') : '—';
    $h = fn ($v) => $v === null ? '—' : App\Support\Presupuestos\Dinero::formatearCantidad($v).' h';
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<title>Informe del activo {{ $activo->codigo }}</title>
<style>
    @page { margin: 32px 36px 44px; }
    body { font-family: Helvetica, Arial, sans-serif; font-size: 9.5pt; color: #1e293b; }
    h1 { font-size: 16pt; margin: 0 0 2px; }
    h2 { font-size: 11pt; margin: 16px 0 6px; padding-bottom: 3px; border-bottom: 1px solid #cbd5e1; }
    .sub { color: #64748b; font-size: 8.5pt; margin: 0 0 10px; }
    table { width: 100%; border-collapse: collapse; }
    th, td { text-align: left; padding: 3px 5px; vertical-align: top; }
    thead th { background: #f1f5f9; font-size: 8pt; text-transform: uppercase; color: #475569; }
    tbody tr { border-bottom: 1px solid #e2e8f0; }
    .ficha td { width: 25%; padding: 2px 5px; }
    .ficha .et { color: #64748b; width: 18%; }
    .aviso { background: #fef3c7; color: #78350f; padding: 6px 8px; margin: 8px 0; }
    .kpi td { border: 1px solid #e2e8f0; text-align: center; padding: 6px; }
    .kpi .v { font-size: 13pt; font-weight: bold; }
    .vacio { color: #64748b; font-style: italic; }
</style>
</head>
<body>
    <h1>{{ $activo->codigo }} · {{ $activo->nombre }}</h1>
    <p class="sub">Informe del activo · últimos 12 meses ({{ $desde->format('d/m/Y') }} – {{ $hasta->format('d/m/Y') }}) · generado por {{ $generadoPor }} el {{ $f($generado) }} · sin importes</p>

    <h2>Ficha técnica</h2>
    <table class="ficha">
        <tr><td class="et">Tipo</td><td>{{ $activo->tipo?->nombre }}</td><td class="et">Estado técnico</td><td>{{ $activo->estado_tecnico?->etiqueta() ?? $activo->estado_tecnico }}</td></tr>
        <tr><td class="et">Proceso</td><td>{{ $activo->proceso?->nombre }}</td><td class="et">Área</td><td>{{ $activo->proceso?->area?->nombre }}</td></tr>
        <tr><td class="et">Subárea</td><td>{{ $activo->subarea?->nombre ?? '—' }}</td><td class="et">Ubicación</td><td>{{ $activo->ubicacion ?? '—' }}</td></tr>
        <tr><td class="et">Marca / modelo</td><td>{{ trim(($activo->marca ?? '').' '.($activo->modelo ?? '')) ?: '—' }}</td><td class="et">N.º de serie</td><td>{{ $activo->numero_serie ?? '—' }}</td></tr>
        <tr><td class="et">Responsable</td><td>{{ $activo->responsable?->name ?? '—' }}</td><td class="et">Infraestructura</td><td>{{ $activo->infraestructura ? $activo->infraestructura->codigo.' · '.$activo->infraestructura->nombre : '—' }}</td></tr>
        <tr><td class="et">Habilitado</td><td>{{ $activo->activo ? 'Sí' : 'No' }}</td><td class="et">Plan preventivo</td><td>{{ $sinPlan ? 'Sin plan preventivo' : 'Cubierto' }}</td></tr>
    </table>
    @if($sinPlan)<p class="aviso">Este activo no tiene un plan preventivo activo ni mantenimientos preventivos programados.</p>@endif

    <h2>Confiabilidad</h2>
    @if($confiabilidad)
        <table class="kpi"><tr>
            <td><div class="v">{{ $confiabilidad['correctivos'] }}</div>correctivos finalizados</td>
            <td><div class="v">{{ $h($confiabilidad['mttr'] ?? null) }}</div>MTTR (h-persona)</td>
            <td><div class="v">{{ $confiabilidad['fallas'] }}</div>fallas no programadas</td>
            <td><div class="v">{{ $h($confiabilidad['horas_fuera'] ?? null) }}</div>fuera de servicio</td>
            <td><div class="v">{{ $h($confiabilidad['mtbf'] ?? null) }}</div>MTBF</td>
        </tr></table>
    @else
        <p class="vacio">Sin correctivos finalizados ni fallas en el período.</p>
    @endif

    <h2>Documentos vigentes</h2>
    @if($documentos->isEmpty())<p class="vacio">Sin documentos.</p>@else
        <table><thead><tr><th>Tipo</th><th>Título</th><th>Vence</th><th>Subido</th></tr></thead><tbody>
        @foreach($documentos as $doc)<tr><td>{{ $doc->tipo->etiqueta() }}</td><td>{{ $doc->titulo }}</td><td>{{ $doc->vence ? $doc->vence->format('d/m/Y').($doc->vencido() ? ' (vencido)' : '') : '—' }}</td><td>{{ $f($doc->created_at) }}</td></tr>@endforeach
        </tbody></table>
    @endif

    <h2>Mantenimientos</h2>
    @if($mantenimientos->isEmpty())<p class="vacio">Sin mantenimientos en el período.</p>@else
        <table><thead><tr><th>Código</th><th>Nombre</th><th>Tipo</th><th>Estado</th><th>Programado</th><th>Finalizado</th></tr></thead><tbody>
        @foreach($mantenimientos as $m)<tr><td>{{ $m->codigo }}</td><td>{{ $m->nombre }}</td><td>{{ $m->tipo?->etiqueta() }}</td><td>{{ $m->estado?->etiqueta() }}</td><td>{{ $d($m->fecha_programada) }}</td><td>{{ $f($m->finalizado_at) }}</td></tr>@endforeach
        </tbody></table>
    @endif

    <h2>Indisponibilidad</h2>
    @if($fallas->isEmpty())<p class="vacio">Sin períodos de indisponibilidad en el período.</p>@else
        <table><thead><tr><th>Inicio</th><th>Fin</th><th>Tipo</th><th>Causa</th></tr></thead><tbody>
        @foreach($fallas as $p)<tr><td>{{ $f($p->inicio_real_at) }}</td><td>{{ $p->fin_real_at ? $f($p->fin_real_at) : 'Abierto' }}</td><td>{{ $p->programada ? 'Programada' : 'Falla' }}</td><td>{{ $p->causa }}</td></tr>@endforeach
        </tbody></table>
    @endif

    @if($tickets->isNotEmpty())
        <h2>Tickets</h2>
        <table><thead><tr><th>Código</th><th>Título</th><th>Prioridad</th><th>Estado</th><th>Registro</th></tr></thead><tbody>
        @foreach($tickets as $t)<tr><td>{{ $t->codigo }}</td><td>{{ $t->titulo }}</td><td>{{ $t->prioridad?->etiqueta() ?? '—' }}</td><td>{{ $t->estado->etiqueta() }}</td><td>{{ $f($t->created_at) }}</td></tr>@endforeach
        </tbody></table>
    @endif
</body>
</html>
