<?php

namespace App\Actions\Actividades;

use App\Models\Operacion;
use App\Models\User;

/**
 * Al cancelar una operación, sus actividades pendientes o en ejecución se cancelan con ella
 * (y sus tareas pendientes), conservando historial y auditoría. Uso interno de CambiarEstadoOperacion,
 * que ya autorizó la cancelación y tiene bloqueada la operación.
 */
class CancelarActividadesDeOperacion
{
    public function __construct(private CambiarEstadoActividad $cambiarEstado) {}

    /** @return int actividades canceladas */
    public function ejecutar(User $actor, Operacion $operacion): int
    {
        $actividades = $operacion->actividades()->noTerminales()->lockForUpdate()->orderBy('id')->get();

        foreach ($actividades as $actividad) {
            // Texto fijo: el motivo libre de la operación queda solo en el historial de la operación.
            $this->cambiarEstado->cancelar($actor, $actividad->setRelation('operacion', $operacion),
                "Cancelada junto con la operación {$operacion->codigo}.", "Cancelada junto con la operación {$operacion->codigo}.");
        }

        return $actividades->count();
    }
}
