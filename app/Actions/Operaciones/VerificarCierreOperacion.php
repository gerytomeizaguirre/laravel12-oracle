<?php

namespace App\Actions\Operaciones;

use App\Models\Operacion;
use App\Queries\Operaciones\RequisitosOrden;
use App\Support\Operaciones\RequisitoCierre;
use Illuminate\Validation\ValidationException;

/**
 * Condiciones del cierre técnico de una operación (ARQUITECTURA_SIGO.md §5, RF-045), evaluadas por RequisitosOrden:
 * - actividades vigentes completadas, sin tareas pendientes y con las evidencias que exige el catálogo;
 * - autorización técnica vigente (M5.3) y recepción técnica conforme sobre el trabajo actual (M5.4);
 * - sin reservas pendientes ni recursos en uso (M9);
 * - sin incidencias abiertas o en atención (M7).
 *
 * M7.4 acredita las incidencias por relaciones explícitas (IncidenciasDeOrden). Que M7 resulte cumplido no
 * habilita finalizar: el control financiero (M10) se exige también aquí. B-08: ControlFinancieroCierre lo da por
 * cumplido solo con un cierre financiero confirmado por un conciliador independiente y vigente.
 */
class VerificarCierreOperacion
{
    public function __construct(private RequisitosOrden $requisitos) {}

    /**
     * @param  bool  $bloquear  dentro de la transacción de cierre: reservas leídas con bloqueo (datos actuales)
     * @return list<string> motivos por los que la operación no puede finalizarse; vacío si puede.
     */
    public function incumplimientos(Operacion $operacion, bool $bloquear = false): array
    {
        return array_map(fn (RequisitoCierre $r) => $r->detalle,
            RequisitosOrden::incumplidos([...$this->requisitos->cierreTecnico($operacion, $bloquear), $this->requisitos->financiero($operacion)]));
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
}
