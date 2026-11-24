<?php

namespace App\Actions\Recursos;

use App\Enums\EstadoReserva;
use App\Models\Actividad;
use App\Models\Operacion;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Al cancelar una operación o una actividad (ARQUITECTURA_SIGO.md): se exige liberar antes los recursos
 * en uso y se cancelan las reservas no entregadas con un motivo fijo del sistema, sin copiar el motivo
 * libre. Se ejecuta dentro de la transacción de quien cancela, con la operación (y la actividad) ya
 * bloqueadas; las reservas de otras actividades no se tocan.
 */
class CancelarReservasPendientes
{
    public function __construct(
        private CambiarEstadoReserva $reservas,
        private BloquearReservas $bloquear,
    ) {}

    /** @return int reservas canceladas */
    public function deOperacion(User $actor, Operacion $operacion): int
    {
        return $this->cancelar($actor, fn () => $operacion->reservas(), 'la operación', "Cancelada junto con la operación {$operacion->codigo}.");
    }

    /** @return int reservas canceladas */
    public function deActividad(User $actor, Actividad $actividad): int
    {
        return $this->cancelar($actor, fn () => $actividad->reservas(), 'la actividad', "Cancelada junto con la actividad {$actividad->codigo}.");
    }

    private function cancelar(User $actor, \Closure $consulta, string $entidad, string $motivo): int
    {
        $vigentes = $this->bloquear->vigentes($consulta);

        $enUso = $vigentes->where('estado', EstadoReserva::EnUso)->sortBy('codigo')->pluck('codigo');
        if ($enUso->isNotEmpty()) {
            throw ValidationException::withMessages([
                'estado' => "No se puede cancelar {$entidad}: libera primero los recursos en uso (".$enUso->take(5)->implode(', ').($enUso->count() > 5 ? '…' : '').').',
            ]);
        }

        $pendientes = $vigentes->where('estado', EstadoReserva::Reservada);
        foreach ($pendientes as $reserva) {
            $this->reservas->marcarCancelada($actor, $reserva, $motivo);
        }

        return $pendientes->count();
    }
}
