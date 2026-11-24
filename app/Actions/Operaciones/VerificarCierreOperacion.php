<?php

namespace App\Actions\Operaciones;

use App\Models\Operacion;
use Illuminate\Validation\ValidationException;

/**
 * Condiciones para finalizar una operación (ARQUITECTURA_SIGO.md):
 * - M4: al menos una actividad no cancelada y todas completadas.
 * - M5: sin reservas pendientes ni recursos en uso.
 * - M6: sin incidencias abiertas o en atención.
 *
 * Cada módulo añade aquí su comprobación. Mientras M4 no exista no puede acreditarse ninguna
 * actividad completada, por lo que la finalización queda bloqueada: nunca se presume cumplida.
 */
class VerificarCierreOperacion
{
    /** @return list<string> motivos por los que la operación no puede finalizarse; vacío si puede. */
    public function incumplimientos(Operacion $operacion): array
    {
        return array_values(array_filter([
            $this->actividades($operacion),
            $this->recursos($operacion),
            $this->incidencias($operacion),
        ]));
    }

    /** @throws ValidationException */
    public function verificar(Operacion $operacion): void
    {
        $motivos = $this->incumplimientos($operacion);
        if ($motivos !== []) {
            throw ValidationException::withMessages([
                'estado' => 'No se puede finalizar la operación. '.implode(' ', array_map('ucfirst', $motivos)),
            ]);
        }
    }

    /*
     * Mientras su módulo no exista, cada condición no puede acreditarse y se informa como pendiente.
     * Al implementarse, cada método devolverá null si se cumple o la causa concreta si no.
     */

    private function actividades(Operacion $operacion): ?string
    {
        // M4: al menos una actividad no cancelada y todas completadas.
        return 'requiere al menos una actividad no cancelada y todas completadas; el módulo de actividades y tareas (M4) todavía no está disponible.';
    }

    private function recursos(Operacion $operacion): ?string
    {
        // M5: sin reservas pendientes ni recursos en uso.
        return 'requiere que no queden reservas pendientes ni recursos en uso; el módulo de recursos y reservas (M5) todavía no está disponible.';
    }

    private function incidencias(Operacion $operacion): ?string
    {
        // M6: sin incidencias abiertas o en atención.
        return 'requiere que no haya incidencias abiertas ni en atención; el módulo de incidencias (M6) todavía no está disponible.';
    }
}
