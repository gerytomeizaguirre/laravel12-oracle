<?php

namespace App\Actions\Operaciones;

use App\Enums\EstadoActividad;
use App\Models\Operacion;
use Illuminate\Validation\ValidationException;

/**
 * Condiciones para finalizar una operación (ARQUITECTURA_SIGO.md):
 * - M4: al menos una actividad no cancelada y todas completadas.
 * - M5: sin reservas pendientes ni recursos en uso.
 * - M6: sin incidencias abiertas o en atención.
 *
 * Cada módulo añade aquí su comprobación. Mientras M5 y M6 no existan, sus condiciones no pueden
 * acreditarse y la finalización sigue bloqueada: nunca se presume cumplida.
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

    /** M4: al menos una actividad no cancelada y todas las no canceladas completadas. */
    private function actividades(Operacion $operacion): ?string
    {
        $conteo = $operacion->actividades()->where('estado', '!=', EstadoActividad::Cancelada->value)->toBase()
            ->selectRaw('count(*) as vigentes')
            ->selectRaw('coalesce(sum(case when estado = ? then 0 else 1 end), 0) as sin_completar', [EstadoActividad::Completada->value])
            ->first();

        return match (true) {
            (int) $conteo->vigentes === 0 => 'requiere al menos una actividad no cancelada; la operación no tiene actividades vigentes.',
            (int) $conteo->sin_completar > 0 => 'requiere completar todas sus actividades; '.$conteo->sin_completar
                .((int) $conteo->sin_completar === 1 ? ' actividad sigue pendiente o en ejecución.' : ' actividades siguen pendientes o en ejecución.'),
            default => null,
        };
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
