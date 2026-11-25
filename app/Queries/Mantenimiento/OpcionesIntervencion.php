<?php

namespace App\Queries\Mantenimiento;

use App\Enums\EstadoActividad;
use App\Enums\TipoIntervencion;
use App\Models\Activo;
use App\Models\IntervencionMantenimiento;
use App\Models\Operacion;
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

        return [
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
