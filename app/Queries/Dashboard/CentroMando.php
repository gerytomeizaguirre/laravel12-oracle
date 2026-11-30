<?php

namespace App\Queries\Dashboard;

use App\Enums\EstadoAlertaCondicion;
use App\Enums\EstadoOcurrencia;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoTecnico;
use App\Enums\Rol;
use App\Enums\TipoIntervencion;
use App\Models\Activo;
use App\Models\AlertaCondicion;
use App\Models\IntervencionMantenimiento;
use App\Models\OcurrenciaMantenimiento;
use App\Models\Operacion;
use App\Models\PlanMantenimiento;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Fase 5 (mejora 3, M11): centro de mando ejecutivo. Consolida, sin fuentes propias, los conteos de PanelOperativo e
 * IndicadoresEconomicos con el estado técnico de los activos, el mantenimiento pendiente y realizado y las alertas de
 * condición. Cada población usa el scope visiblePara de su entidad (mismo alcance que listados y fichas) y los mismos
 * filtros de área y proceso.
 *
 * Solo definiciones estables de D-11 §2.2 o conteos directos de estado. No se calculan (pendientes de B-16, B-25 o de
 * definiciones de D-11): criticidad de activos, disponibilidad porcentual, MTBF/OEE, cumplimiento preventivo en
 * porcentaje ni tiempo de cierre técnico.
 */
class CentroMando
{
    public function __construct(private PanelOperativo $panel) {}

    /**
     * Vista ejecutiva: Administrador, Supervisor y Auditor (cada uno con su alcance). El Operador conserva su panel
     * operativo; excluirlo del centro de mando es una decisión provisional de la Fase 5 pendiente de ratificar.
     */
    public static function disponiblePara(User $actor): bool
    {
        return in_array($actor->rolDefinido(), [Rol::Administrador, Rol::Supervisor, Rol::Auditor], true);
    }

    /** @return array<string, mixed> */
    public function consultar(User $actor, ?int $areaId, ?int $procesoId, CarbonImmutable $desde, CarbonImmutable $hasta): array
    {
        $base = $this->panel->consultar($actor, $areaId, $procesoId);
        $ordenes = Operacion::query()->visiblePara($actor)
            ->when($areaId, fn (Builder $q) => $q->where('area_id', $areaId))
            ->when($procesoId, fn (Builder $q) => $q->where('proceso_id', $procesoId));
        $activos = Activo::query()->visiblePara($actor)->where('activos.activo', true)
            ->when($procesoId, fn (Builder $q) => $q->where('activos.proceso_id', $procesoId))
            ->when($areaId, fn (Builder $q) => $q->whereHas('proceso', fn (Builder $p) => $p->where('area_id', $areaId)));
        $planes = PlanMantenimiento::query()->visiblePara($actor)
            ->when($procesoId, fn (Builder $q) => $q->where('proceso_id', $procesoId))
            ->when($areaId, fn (Builder $q) => $q->whereHas('proceso', fn (Builder $p) => $p->where('area_id', $areaId)));
        // Límites civiles del período convertidos a UTC antes de filtrar instantes (D-11 §2.1.2).
        $inicioUtc = CarbonImmutable::createFromFormat('!Y-m-d', $desde->format('Y-m-d'), Operacion::ZONA)->utc();
        $finUtc = CarbonImmutable::createFromFormat('!Y-m-d', $hasta->format('Y-m-d'), Operacion::ZONA)->addDay()->utc();

        $porEstadoTecnico = (clone $activos)->toBase()->selectRaw('estado_tecnico, count(*) as total')->groupBy('estado_tecnico')->pluck('total', 'estado_tecnico');
        $pendientes = array_sum(array_map(fn (array $e) => $e['total'],
            array_filter($base['operaciones']['estados'], fn (string $estado) => ! EstadoOperacion::from($estado)->terminal(), ARRAY_FILTER_USE_KEY)));
        $intervenciones = IntervencionMantenimiento::query()->whereIn('operacion_id', (clone $ordenes)->select('operaciones.id'))
            ->where('fin_real', '>=', $inicioUtc)->where('fin_real', '<', $finUtc)
            ->toBase()->selectRaw('tipo, count(*) as total')->groupBy('tipo')->pluck('total', 'tipo');
        $ocurrenciasPeriodo = OcurrenciaMantenimiento::query()->whereIn('plan_mantenimiento_id', (clone $planes)->select('planes_mantenimiento.id'))
            ->where('fecha_programada', '>=', $desde->format('Y-m-d'))->where('fecha_programada', '<=', $hasta->format('Y-m-d'))
            ->toBase()->selectRaw('estado, count(*) as total')->groupBy('estado')->pluck('total', 'estado');

        return [
            'activos' => [
                'total' => (int) $porEstadoTecnico->sum(),
                'por_estado' => collect(EstadoTecnico::cases())->mapWithKeys(fn (EstadoTecnico $e) => [$e->value => ['nombre' => $e->etiqueta(),
                    'total' => (int) ($porEstadoTecnico[$e->value] ?? 0)]])->all(),
                'atencion' => (clone $activos)->whereIn('estado_tecnico', [EstadoTecnico::Averiado->value, EstadoTecnico::FueraDeServicio->value])
                    ->with('proceso:id,codigo,nombre')->orderBy('codigo')->limit(10)->get(['id', 'codigo', 'nombre', 'estado_tecnico', 'proceso_id']),
            ],
            'trabajo' => [
                // D-11 §2.2 «Trabajo pendiente»: cada orden una vez; vencidas ⊂ pendientes; en plazo = pendientes − vencidas.
                'pendientes' => $pendientes,
                'vencidas' => $base['operaciones']['atrasadas'],
                'en_plazo' => $pendientes - $base['operaciones']['atrasadas'],
                'estados' => $base['operaciones']['estados'],
                'actividades' => $base['actividades']['estados'],
                'actividades_atrasadas' => $base['actividades']['atrasadas'],
            ],
            'mantenimiento' => [
                'planes_activos' => $base['mantenimiento']['planes_activos'],
                'ocurrencias_pendientes' => OcurrenciaMantenimiento::query()->whereIn('plan_mantenimiento_id', (clone $planes)->select('planes_mantenimiento.id'))
                    ->whereIn('estado', [EstadoOcurrencia::Bloqueada->value, EstadoOcurrencia::Fallida->value, EstadoOcurrencia::Vencida->value])->count(),
                'ocurrencias_vencidas' => $base['mantenimiento']['ocurrencias_vencidas'],
                'preventivas_abiertas' => (clone $ordenes)->whereHas('ocurrenciaPreventiva')->noTerminales()->count(),
                'ocurrencias_periodo' => collect(EstadoOcurrencia::cases())->mapWithKeys(fn (EstadoOcurrencia $e) => [$e->value => ['nombre' => $e->etiqueta(),
                    'total' => (int) ($ocurrenciasPeriodo[$e->value] ?? 0)]])->all(),
                'realizadas' => collect(TipoIntervencion::cases())->mapWithKeys(fn (TipoIntervencion $t) => [$t->value => ['nombre' => $t->etiqueta(),
                    'total' => (int) ($intervenciones[$t->value] ?? 0)]])->all(),
            ],
            'incidencias' => [
                'tickets_abiertos' => $base['tickets']['abiertos'],
                'tickets_atencion' => $base['tickets']['atencion'],
                'tickets_criticos' => $base['tickets']['criticos'],
                'correctivos_abiertos' => $base['mantenimiento']['correctivos_abiertos'],
                'alertas_abiertas' => $actor->can('viewAny', AlertaCondicion::class)
                    ? AlertaCondicion::query()->whereIn('activo_id', (clone $activos)->select('activos.id'))
                        ->where('estado', EstadoAlertaCondicion::Abierta->value)->count()
                    : null,
            ],
            // Mismo criterio y la misma consulta que el panel (presupuestos.consultar); sin permiso no llega a la vista.
            'finanzas' => $base['finanzas'],
            'proyectos' => ['activos' => $base['proyectos']['activos'], 'total' => $base['proyectos']['total']],
        ];
    }
}
