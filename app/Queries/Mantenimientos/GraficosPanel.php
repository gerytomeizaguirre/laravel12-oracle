<?php

namespace App\Queries\Mantenimientos;

use App\Enums\Criticidad;
use App\Enums\EstadoMantenimiento;
use App\Enums\EstadoTareaTrabajo;
use App\Enums\Rol;
use App\Enums\TipoMantenimiento;
use App\Models\Activo;
use App\Models\Mantenimiento;
use App\Models\Operacion;
use App\Models\TareaTrabajo;
use App\Models\User;

/**
 * Fase 2 (D): series de los gráficos del panel de control. Todas parten de los mismos alcances de consulta que los
 * listados (visiblePara), por lo que nunca muestran cifras globales a quien solo consulta algunas áreas. El Operador ve
 * sus propias tareas (trabajo asignado); el resto, las tareas de su alcance.
 */
class GraficosPanel
{
    /** @return array{estados: list<array{etiqueta: string, valor: int, clave: string}>, tipos: list<array{etiqueta: string, valor: int, clave: string}>, tareas: array{completadas: int, al_dia: int, atrasadas: int, propias: bool}, criticidad: list<array{etiqueta: string, valor: int, clave: string}>|null, agenda: array{hoy: int, proximas: int}|null} */
    public function consultar(User $actor): array
    {
        $hoy = now(Operacion::ZONA)->toDateString();

        $porEstado = Mantenimiento::query()->visiblePara($actor)->selectRaw('estado, count(*) as total')->groupBy('estado')->pluck('total', 'estado');
        $estados = array_map(fn (EstadoMantenimiento $e) => ['clave' => $e->value, 'etiqueta' => $e->etiqueta(), 'valor' => (int) ($porEstado[$e->value] ?? 0)],
            EstadoMantenimiento::cases());

        $porTipo = Mantenimiento::query()->visiblePara($actor)->where('estado', '!=', EstadoMantenimiento::Cancelado->value)
            ->selectRaw('tipo, count(*) as total')->groupBy('tipo')->pluck('total', 'tipo');
        $tipos = array_map(fn (TipoMantenimiento $t) => ['clave' => $t->value, 'etiqueta' => $t->etiqueta(), 'valor' => (int) ($porTipo[$t->value] ?? 0)],
            TipoMantenimiento::cases());

        $propias = $actor->rolDefinido() === Rol::Operador;
        $tareas = TareaTrabajo::query()->visiblePara($actor)->when($propias, fn ($q) => $q->where('responsable_id', $actor->id));
        $completada = EstadoTareaTrabajo::Completada->value;
        $resumenTareas = [
            'completadas' => (clone $tareas)->where('estado', $completada)->count(),
            'atrasadas' => (clone $tareas)->where('estado', '!=', $completada)->whereDate('fecha_prevista', '<', $hoy)->count(),
            'al_dia' => (clone $tareas)->where('estado', '!=', $completada)
                ->where(fn ($q) => $q->whereNull('fecha_prevista')->orWhereDate('fecha_prevista', '>=', $hoy))->count(),
            'propias' => $propias,
        ];

        $criticidad = null;
        if ($actor->can('viewAny', Activo::class)) {
            $porCriticidad = Activo::query()->visiblePara($actor)->where('activos.activo', true)
                ->join('infraestructuras_criticas as ic', 'ic.id', '=', 'activos.infraestructura_id')
                ->selectRaw('ic.criticidad as criticidad, count(*) as total')->groupBy('ic.criticidad')->pluck('total', 'criticidad');
            $criticidad = array_map(fn (Criticidad $c) => ['clave' => $c->value, 'etiqueta' => $c->etiqueta(), 'valor' => (int) ($porCriticidad[$c->value] ?? 0)],
                Criticidad::cases());
        }

        // Agenda personal para quien ejecuta trabajo (Operador y Supervisor): solo tareas asignadas a la propia cuenta.
        $agenda = null;
        if (in_array($actor->rolDefinido(), [Rol::Operador, Rol::Supervisor], true)) {
            $propiasPendientes = TareaTrabajo::query()->where('responsable_id', $actor->id)->where('estado', '!=', $completada);
            $agenda = [
                'hoy' => (clone $propiasPendientes)->whereDate('fecha_prevista', $hoy)->count(),
                'proximas' => (clone $propiasPendientes)->whereDate('fecha_prevista', '>', $hoy)
                    ->whereDate('fecha_prevista', '<=', now(Operacion::ZONA)->addDays(7)->toDateString())->count(),
            ];
        }

        return ['estados' => $estados, 'tipos' => $tipos, 'tareas' => $resumenTareas, 'criticidad' => $criticidad, 'agenda' => $agenda];
    }
}
