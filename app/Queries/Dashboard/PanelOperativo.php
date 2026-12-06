<?php

namespace App\Queries\Dashboard;

use App\Enums\EstadoActividad;
use App\Enums\EstadoOcurrencia;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoReserva;
use App\Enums\EstadoSolicitudAutorizacion;
use App\Enums\EstadoTarea;
use App\Enums\EstadoTicket;
use App\Enums\Prioridad;
use App\Enums\TipoAutorizacion;
use App\Models\Actividad;
use App\Models\OcurrenciaMantenimiento;
use App\Models\Operacion;
use App\Models\PlanMantenimiento;
use App\Models\Proyecto;
use App\Models\Recurso;
use App\Models\Reserva;
use App\Models\SolicitudAutorizacion;
use App\Models\Tarea;
use App\Models\Ticket;
use App\Models\User;
use App\Queries\Presupuestos\VigenciaCierreFinanciero;
use App\Queries\Proyectos\IndicadoresEntregablesProyecto;
use Illuminate\Database\Eloquent\Builder;

/** Conteos de estado actual. Cada origen se agrega por separado para evitar multiplicaciones por JOIN. */
class PanelOperativo
{
    public function __construct(private IndicadoresEconomicos $economicos, private IndicadoresEntregablesProyecto $avanceProyectos,
        private VigenciaCierreFinanciero $vigencia) {}

    public function consultar(User $actor, ?int $areaId, ?int $procesoId): array
    {
        $ordenes = Operacion::query()->visiblePara($actor)
            ->when($areaId, fn (Builder $q) => $q->where('area_id', $areaId))
            ->when($procesoId, fn (Builder $q) => $q->where('proceso_id', $procesoId));
        $ordenesFinancieras = Operacion::query()->finanzasVisiblesPara($actor)
            ->when($areaId, fn (Builder $q) => $q->where('area_id', $areaId))
            ->when($procesoId, fn (Builder $q) => $q->where('proceso_id', $procesoId));
        $actividades = Actividad::query()->visiblePara($actor)
            ->whereIn('operacion_id', (clone $ordenes)->select('operaciones.id'));
        $tickets = Ticket::query()->visiblePara($actor)
            ->when($procesoId, fn (Builder $q) => $q->where('proceso_id', $procesoId))
            ->when($areaId, fn (Builder $q) => $q->whereHas('proceso', fn (Builder $p) => $p->where('area_id', $areaId)));
        $proyectos = Proyecto::query()->visiblePara($actor)
            ->whereIn('operacion_id', (clone $ordenes)->select('operaciones.id'));
        $planes = PlanMantenimiento::query()->visiblePara($actor)
            ->when($procesoId, fn (Builder $q) => $q->where('proceso_id', $procesoId))
            ->when($areaId, fn (Builder $q) => $q->whereHas('proceso', fn (Builder $p) => $p->where('area_id', $areaId)));
        $recursos = Recurso::query()->visiblePara($actor)
            ->when($areaId, fn (Builder $q) => $q->where('area_id', $areaId))
            ->when($procesoId, fn (Builder $q) => $q->where('proceso_id', $procesoId));
        $reservas = Reserva::query()->visiblePara($actor)
            ->whereIn('recurso_id', (clone $recursos)->select('recursos.id'));
        $proyectosRecientes = (clone $proyectos)->orderByDesc('id')->limit(5)->get(['id', 'codigo', 'operacion_id']);
        $avances = $this->avanceProyectos->paraProyectos($proyectosRecientes);

        // E2.3C (P5): una solicitud cuyos datos económicos cambiaron no se cuenta como pendiente vigente.
        $cierres = $actor->can('presupuestos.consultar') ? $this->vigencia->contarPendientes((clone $ordenesFinancieras)->select('operaciones.id')) : null;

        return [
            'operaciones' => ['total' => (clone $ordenes)->count(), 'estados' => $this->estados($ordenes, EstadoOperacion::cases()),
                'atrasadas' => (clone $ordenes)->atrasadas()->count(),
                'recientes' => (clone $ordenes)->noTerminales()->orderBy('fecha_limite')->limit(5)->get(['id', 'codigo', 'nombre', 'estado', 'fecha_limite'])],
            'actividades' => ['estados' => $this->estados($actividades, EstadoActividad::cases()),
                'atrasadas' => (clone $actividades)->atrasadas()->count(),
                'tareas_pendientes' => Tarea::query()->where('estado', EstadoTarea::Pendiente->value)
                    ->whereIn('actividad_id', (clone $actividades)->where('responsable_id', $actor->id)->select('actividades.id'))->count(),
                'propias' => (clone $actividades)->where('responsable_id', $actor->id)->noTerminales()->orderBy('fecha_limite')->limit(5)
                    ->get(['id', 'codigo', 'nombre', 'estado', 'fecha_limite'])],
            'tickets' => ['abiertos' => (clone $tickets)->whereNotIn('estado', [EstadoTicket::Resuelto->value, EstadoTicket::Descartado->value])->count(),
                'atencion' => (clone $tickets)->where('estado', EstadoTicket::ConMantenimiento->value)->count(),
                'criticos' => (clone $tickets)->where('prioridad', Prioridad::Critica->value)->whereNotIn('estado', [EstadoTicket::Resuelto->value, EstadoTicket::Descartado->value])->count()],
            'proyectos' => ['total' => (clone $proyectos)->count(),
                'activos' => (clone $proyectos)->whereHas('operacion', fn (Builder $q) => $q->noTerminales())->count(),
                'recientes' => $proyectosRecientes, 'avances' => $avances],
            'mantenimiento' => ['planes_activos' => (clone $planes)->where('activo', true)->count(),
                'ocurrencias_vencidas' => OcurrenciaMantenimiento::query()->where('estado', EstadoOcurrencia::Vencida->value)
                    ->whereIn('plan_mantenimiento_id', (clone $planes)->select('planes_mantenimiento.id'))->count(),
                'correctivos_abiertos' => (clone $ordenes)->whereHas('ordenCorrectiva')->noTerminales()->count()],
            'recursos' => ['total' => (clone $recursos)->count(), 'reservadas' => (clone $reservas)->where('estado', EstadoReserva::Reservada->value)->count(),
                'en_uso' => (clone $reservas)->where('estado', EstadoReserva::EnUso->value)->count(),
                'devoluciones_pendientes' => (clone $reservas)->where('estado', EstadoReserva::EnUso->value)->where('fin', '<', now())->count()],
            // Solo solicitudes técnicas: las presupuestarias (M10.1) usan el mismo motor pero no son autorizaciones técnicas.
            'pendientes' => ['autorizaciones_tecnicas' => SolicitudAutorizacion::query()->where('estado', EstadoSolicitudAutorizacion::Pendiente->value)
                ->where('tipo', TipoAutorizacion::Tecnica->value)
                ->whereIn('operacion_id', (clone $ordenes)->select('operaciones.id'))->count()],
            'finanzas' => $actor->can('presupuestos.consultar') ? [
                'monedas' => $this->economicos->consultar($ordenesFinancieras),
                'solicitudes_pendientes' => $cierres['vigentes'],
                'solicitudes_desactualizadas' => $cierres['desactualizadas'],
                'mensaje' => 'El cierre financiero definitivo sigue pendiente de autorización institucional.',
            ] : null,
        ];
    }

    private function estados(Builder $consulta, array $estados): array
    {
        $conteos = (clone $consulta)->toBase()->selectRaw('estado, count(*) as total')->groupBy('estado')->pluck('total', 'estado');
        $resultado = [];
        foreach ($estados as $estado) {
            $resultado[$estado->value] = ['nombre' => $estado->etiqueta(), 'total' => (int) ($conteos[$estado->value] ?? 0)];
        }

        return $resultado;
    }
}
