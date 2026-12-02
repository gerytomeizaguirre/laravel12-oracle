<?php

namespace App\Queries\Mantenimiento;

use App\Enums\EstadoOcurrencia;
use App\Enums\EstadoOperacion;
use App\Models\Activo;
use App\Models\Evidencia;
use App\Models\IntervencionMantenimiento;
use App\Models\Operacion;
use App\Models\PlanMantenimiento;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * M6.3 (RF-053): historial técnico individual de un activo con datos realmente registrados.
 *
 * - Órdenes del activo (su activo_id) y órdenes sin activo cuya intervención lo identifica; preventivas (M6.2),
 *   correctivas (M6.4) y generales, diferenciadas por su origen.
 * - Solo las órdenes que la cuenta puede consultar (Operacion::visiblePara, mismo criterio que OperacionPolicy::view):
 *   un Operador ve las suyas; un Supervisor, las de sus áreas y procesos.
 * - Evidencias solo de actividades visibles (ActividadPolicy::view protege además la descarga).
 * - Planes preventivos del activo visibles para la cuenta, con su próxima fecha y ocurrencias por revisar.
 * Sin predicciones ni indicadores calculados: se conservan aunque el activo o el plan estén inactivos.
 */
class HistorialTecnicoActivo
{
    /** @return array{pendientes: LengthAwarePaginator, anteriores: LengthAwarePaginator, evidencias: Collection, planes: Collection} */
    public function consultar(Activo $activo, User $actor, int $porPagina = 10): array
    {
        $relaciones = [
            'intervencion' => fn ($q) => $q->with(['ejecutor:id,name', 'periodoIndisponibilidad:id,inicio_real_at,fin_real_at']),
            'ocurrenciaPreventiva:id,operacion_id,plan_mantenimiento_id,fecha_programada',
            'ocurrenciaPreventiva.plan:id,codigo',
            // M6.4: reporte correctivo (origen, instante y falla reportada).
            'ordenCorrectiva:id,operacion_id,origen,fecha_reporte,falla_reportada,reportado_por_id',
            'ordenCorrectiva.reportadoPor:id,name',
            'supervisor:id,name',
            'ultimaRecepcion:recepciones_orden.id,recepciones_orden.operacion_id,numero,estado',
        ];
        $columnas = ['operaciones.id', 'codigo', 'nombre', 'estado', 'prioridad', 'supervisor_id', 'fecha_inicio', 'fecha_limite', 'activo_id', 'area_id', 'proceso_id'];
        $finIntervencion = IntervencionMantenimiento::query()->select('fin_real')->whereColumn('operacion_id', 'operaciones.id');

        $pendientes = $this->ordenes($activo, $actor)->noTerminales()->with($relaciones)
            ->orderBy('fecha_inicio')->orderBy('operaciones.id')
            ->paginate($porPagina, $columnas, 'pendientes')->withQueryString()->fragment('historial-tecnico');
        $anteriores = $this->ordenes($activo, $actor)
            ->whereIn('estado', [EstadoOperacion::Finalizada->value, EstadoOperacion::Cancelada->value])->with($relaciones)
            ->orderByDesc($finIntervencion)->orderByDesc('fecha_inicio')->orderByDesc('operaciones.id')
            ->paginate($porPagina, $columnas, 'anteriores')->withQueryString()->fragment('historial-tecnico');

        $ids = $pendientes->getCollection()->merge($anteriores->getCollection())->pluck('id');
        $evidencias = $ids->isEmpty() ? collect() : Evidencia::query()
            ->whereHas('actividad', fn (Builder $q) => $q->whereIn('operacion_id', $ids)->visiblePara($actor))
            ->with('actividad:id,operacion_id,codigo')->orderBy('id')->get(['id', 'actividad_id', 'nombre_original'])
            ->groupBy(fn (Evidencia $e) => (int) $e->actividad->operacion_id);

        $planes = PlanMantenimiento::query()->visiblePara($actor)->where('activo_id', $activo->id)
            ->withCount(['ocurrencias as por_revisar_count' => fn ($q) => $q->whereIn('estado', [
                EstadoOcurrencia::Vencida->value, EstadoOcurrencia::Bloqueada->value, EstadoOcurrencia::Fallida->value])])
            ->orderByDesc('activo')->orderBy('codigo')->get(['id', 'codigo', 'nombre', 'activo', 'proxima_fecha', 'periodicidad']);

        return compact('pendientes', 'anteriores', 'evidencias', 'planes');
    }

    /** @return Builder<Operacion> */
    private function ordenes(Activo $activo, User $actor): Builder
    {
        return Operacion::query()->visiblePara($actor)->where(fn (Builder $q) => $q->where('operaciones.activo_id', $activo->id)
            ->orWhereIn('operaciones.id', IntervencionMantenimiento::query()->select('operacion_id')->where('activo_id', $activo->id)));
    }
}
