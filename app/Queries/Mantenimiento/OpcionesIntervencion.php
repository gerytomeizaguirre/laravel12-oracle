<?php

namespace App\Queries\Mantenimiento;

use App\Enums\EstadoActividad;
use App\Enums\TipoIntervencion;
use App\Models\Activo;
use App\Models\IntervencionMantenimiento;
use App\Models\Operacion;
use App\Models\PeriodoIndisponibilidad;
use App\Models\User;

/**
 * M6.3: opciones del formulario de intervención, derivadas de la orden (GuardarIntervencion vuelve a validarlas):
 * ejecutores = responsables de actividades vigentes; activos solo si la orden no fija uno; tipos según el origen.
 */
class OpcionesIntervencion
{
    /** @return array<string, mixed> */
    public function consultar(Operacion $operacion, ?IntervencionMantenimiento $actual = null): array
    {
        $preventiva = $operacion->ocurrenciaPreventiva()->exists();
        $correctiva = $operacion->ordenCorrectiva()->exists();
        $responsables = $operacion->actividades()->where('estado', '!=', EstadoActividad::Cancelada->value)->select('responsable_id');
        $activos = collect();
        if ($operacion->activo_id === null && $operacion->proceso_id !== null) {
            $activos = Activo::query()->where('proceso_id', $operacion->proceso_id)
                ->when($operacion->subarea_id !== null, fn ($q) => $q->where('subarea_id', $operacion->subarea_id))
                ->where(fn ($q) => $q->where('activo', true)->when($actual?->activo_id, fn ($q, $id) => $q->orWhere('id', $id)))
                ->orderBy('codigo')->get(['id', 'codigo', 'nombre', 'activo']);
        }

        // B-26: períodos B-25 de los activos posibles (el de la orden o los de su alcance), más recientes primero; el
        // vínculo vigente siempre aparece. GuardarIntervencion vuelve a comprobar activo e intervalo.
        $activosPosibles = $operacion->activo_id !== null ? collect([(int) $operacion->activo_id]) : $activos->pluck('id');
        $periodos = collect();
        if ($activosPosibles->isNotEmpty()) {
            // Dos consultas: MySQL/Percona no admite LIMIT dentro de una subconsulta IN.
            $ids = PeriodoIndisponibilidad::query()->whereIn('activo_id', $activosPosibles)
                ->orderByDesc('inicio_real_at')->orderByDesc('id')->limit(50)->pluck('id')
                ->when($actual?->periodo_indisponibilidad_id, fn ($c, $id) => $c->push((int) $id))->unique();
            $periodos = PeriodoIndisponibilidad::query()->whereIn('id', $ids)->with('activo:id,codigo')
                ->orderByDesc('inicio_real_at')->orderByDesc('id')
                ->get(['id', 'activo_id', 'inicio_real_at', 'fin_real_at', 'programada', 'causa']);
        }

        return [
            'periodos' => $periodos,
            'legado' => $actual?->indisponibilidad_minutos,
            'preventiva' => $preventiva,
            'correctiva' => $correctiva,
            'tipos' => match (true) {
                $preventiva => [TipoIntervencion::Preventiva],
                $correctiva => [TipoIntervencion::Correctiva],
                default => [TipoIntervencion::Correctiva, TipoIntervencion::Inspeccion],
            },
            'ejecutores' => User::query()->whereIn('id', $responsables)
                ->where(fn ($q) => $q->where('activo', true)->when($actual?->ejecutor_id, fn ($q, $id) => $q->orWhere('id', $id)))
                ->orderBy('name')->get(['id', 'name', 'cargo', 'activo']),
            'activos' => $activos,
        ];
    }
}
