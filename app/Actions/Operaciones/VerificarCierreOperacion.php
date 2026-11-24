<?php

namespace App\Actions\Operaciones;

use App\Actions\Recursos\BloquearReservas;
use App\Enums\EstadoActividad;
use App\Enums\EstadoReserva;
use App\Models\Operacion;
use Illuminate\Validation\ValidationException;

/**
 * Condiciones para finalizar una operación (ARQUITECTURA_SIGO.md):
 * - M4: al menos una actividad no cancelada y todas completadas.
 * - M5: sin reservas pendientes ni recursos en uso.
 * - M6: sin incidencias abiertas o en atención.
 *
 * Cada módulo añade aquí su comprobación. Mientras M6 no exista, su condición no puede acreditarse
 * y la finalización sigue bloqueada: nunca se presume cumplida.
 */
class VerificarCierreOperacion
{
    public function __construct(private BloquearReservas $reservas) {}

    /**
     * @param  bool  $bloquear  dentro de la transacción de cierre: reservas leídas con bloqueo (datos actuales)
     * @return list<string> motivos por los que la operación no puede finalizarse; vacío si puede.
     */
    public function incumplimientos(Operacion $operacion, bool $bloquear = false): array
    {
        return array_values(array_filter([
            $this->actividades($operacion),
            $this->recursos($operacion, $bloquear),
            $this->incidencias($operacion),
        ]));
    }

    /** @throws ValidationException */
    public function verificar(Operacion $operacion): void
    {
        $motivos = $this->incumplimientos($operacion, bloquear: true);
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

    /** M5: sin reservas pendientes de entrega ni recursos en uso (deben cancelarse o liberarse). */
    private function recursos(Operacion $operacion, bool $bloquear): ?string
    {
        $estados = $bloquear
            ? $this->reservas->vigentes(fn () => $operacion->reservas())->pluck('estado')
            : $operacion->reservas()->vigentes()->get(['estado'])->pluck('estado');
        $pendientes = $estados->filter(fn (EstadoReserva $e) => $e === EstadoReserva::Reservada)->count();
        $enUso = $estados->filter(fn (EstadoReserva $e) => $e === EstadoReserva::EnUso)->count();

        if ($pendientes === 0 && $enUso === 0) {
            return null;
        }

        return 'requiere que no queden reservas pendientes ni recursos en uso; '.implode(' y ', array_filter([
            $pendientes > 0 ? $pendientes.($pendientes === 1 ? ' reserva sigue pendiente (cancélala si ya no se usará)' : ' reservas siguen pendientes (cancélalas si ya no se usarán)') : null,
            $enUso > 0 ? $enUso.($enUso === 1 ? ' recurso sigue en uso (libéralo)' : ' recursos siguen en uso (libéralos)') : null,
        ])).'.';
    }

    private function incidencias(Operacion $operacion): ?string
    {
        // M6: sin incidencias abiertas o en atención.
        return 'requiere que no haya incidencias abiertas ni en atención; el módulo de incidencias (M6) todavía no está disponible.';
    }
}
