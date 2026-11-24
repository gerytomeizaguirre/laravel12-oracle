<?php

namespace App\Actions\Actividades;

use App\Models\Actividad;
use App\Models\Operacion;

/**
 * Relee y bloquea una actividad junto con su operación dentro de la transacción en curso.
 * Orden fijo (operación y después actividad), el mismo que usa la cancelación de operaciones,
 * para no provocar interbloqueos en el motor de producción.
 */
class BloquearActividad
{
    public function __invoke(Actividad $actividad): Actividad
    {
        $operacion = Operacion::query()->lockForUpdate()->findOrFail($actividad->operacion_id);
        $bloqueada = Actividad::query()->lockForUpdate()->findOrFail($actividad->getKey());

        return $bloqueada->setRelation('operacion', $operacion);
    }
}
