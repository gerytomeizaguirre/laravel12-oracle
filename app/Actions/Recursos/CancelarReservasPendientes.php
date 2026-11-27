<?php

namespace App\Actions\Recursos;

use App\Enums\EstadoReserva;
use App\Models\Actividad;
use App\Models\Operacion;
use App\Models\Reserva;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * RF-077 (M9.4): integración de la cancelación de una orden o actividad (M5) con sus reservas (M9).
 *
 * Dos fases dentro de la transacción de quien cancela, que ya bloqueó la operación (y la actividad):
 *  1. verificar*(): bloquea activos M3 → recursos → reservas vigentes y rechaza la cancelación completa si alguna
 *     reserva está «en uso» (entregada con unidades pendientes, con o sin devoluciones parciales, incluidas las
 *     heredadas sin movimientos). Nunca se inventa una devolución ni se libera capacidad artificialmente.
 *  2. cancelar(): después de registrar la transición M5, cancela las reservas no entregadas (futuras, en curso o
 *     con período vencido sin entrega) con un motivo fijo del sistema; el motivo libre nunca se copia. La bitácora
 *     guarda el origen y la transición que la causó. Las liberadas y canceladas no se tocan (ni se reauditan).
 *
 * No llama de vuelta a M5: la acción M5 coordina y esta clase solo opera sobre reservas.
 */
class CancelarReservasPendientes
{
    public const BLOQUEO_ORDEN = 'No se puede cancelar la orden porque existen recursos entregados pendientes de devolución';

    public const BLOQUEO_ACTIVIDAD = 'No se puede cancelar la actividad porque existen recursos entregados pendientes de devolución';

    public function __construct(
        private CambiarEstadoReserva $reservas,
        private BloquearReservas $bloquear,
    ) {}

    /** @return Collection<int, Reserva> reservas no entregadas (bloqueadas) que se cancelarán con la orden */
    public function verificarOperacion(User $actor, Operacion $operacion): Collection
    {
        return $this->verificar($actor, fn () => $operacion->reservas(), self::BLOQUEO_ORDEN);
    }

    /** @return Collection<int, Reserva> reservas no entregadas (bloqueadas) de esa actividad, y solo de ella */
    public function verificarActividad(User $actor, Actividad $actividad): Collection
    {
        return $this->verificar($actor, fn () => $actividad->reservas(), self::BLOQUEO_ACTIVIDAD);
    }

    /**
     * @param  Collection<int, Reserva>  $pendientes  devueltas por verificar*() en la misma transacción
     * @param  array{origen: 'operacion'|'actividad', transicion_id: int}  $referencia
     * @return int reservas canceladas
     */
    public function cancelar(User $actor, Collection $pendientes, string $motivo, array $referencia): int
    {
        foreach ($pendientes as $reserva) {
            $this->reservas->marcarCancelada($actor, $reserva, $motivo, $referencia);
        }

        return $pendientes->count();
    }

    private function verificar(User $actor, \Closure $consulta, string $bloqueo): Collection
    {
        $vigentes = $this->bloquear->vigentes($consulta);

        $enUso = $vigentes->where('estado', EstadoReserva::EnUso)->sortBy('codigo');
        if ($enUso->isNotEmpty()) {
            // Privacidad: solo se individualizan (código y cantidad) las reservas de recursos que la cuenta puede
            // consultar. Las demás bloquean igual, pero se mencionan de forma genérica, sin códigos ni cantidades.
            $visibles = $enUso->filter(fn (Reserva $r) => Gate::forUser($actor)->allows('view', $r->recurso))
                ->map(fn (Reserva $r) => "{$r->codigo}: pendiente {$r->recurso->formatearCantidad($r->cantidadPendiente())}")->values();
            $hayOcultas = $visibles->count() < $enUso->count();
            $mensaje = $bloqueo
                .($visibles->isEmpty() ? '' : ' ('.$visibles->take(5)->implode('; ').($visibles->count() > 5 ? '…' : '').')')
                .'. '.($visibles->isEmpty() ? '' : 'Registra la devolución desde el detalle de cada recurso.')
                .($hayOcultas ? ($visibles->isEmpty() ? '' : ' ').'Hay recursos entregados que no tienes autorización para consultar: su devolución la registra quien custodia el recurso.' : '');

            throw ValidationException::withMessages(['estado' => $mensaje]);
        }

        return $vigentes->where('estado', EstadoReserva::Reservada)->values();
    }
}
