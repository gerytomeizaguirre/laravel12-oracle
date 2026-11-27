<?php

namespace App\Queries\Recursos;

use App\Enums\EstadoReserva;
use App\Models\Actividad;
use App\Models\Operacion;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * M9.4: qué ocurriría con las reservas al cancelar una orden o una actividad, para avisarlo antes de confirmar.
 * Cuenta todas las reservas vigentes (no solo las visibles ni las de una página), con una sola consulta agregada.
 * Es informativa: CancelarReservasPendientes vuelve a comprobarlo con las filas bloqueadas.
 */
class ImpactoCancelacion
{
    /** @return array{por_cancelar: int, pendientes_devolucion: int} */
    public function deOperacion(Operacion $operacion): array
    {
        return $this->contar($operacion->reservas());
    }

    /** @return array{por_cancelar: int, pendientes_devolucion: int} */
    public function deActividad(Actividad $actividad): array
    {
        return $this->contar($actividad->reservas());
    }

    private function contar(HasMany|Builder $reservas): array
    {
        $conteo = $reservas->vigentes()->toBase()->selectRaw('estado, count(*) as total')->groupBy('estado')->pluck('total', 'estado');

        return [
            'por_cancelar' => (int) ($conteo[EstadoReserva::Reservada->value] ?? 0),
            'pendientes_devolucion' => (int) ($conteo[EstadoReserva::EnUso->value] ?? 0),
        ];
    }
}
