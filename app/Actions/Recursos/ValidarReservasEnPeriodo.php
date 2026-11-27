<?php

namespace App\Actions\Recursos;

use App\Models\Reserva;
use Closure;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

/**
 * Al reprogramar una operación o una actividad, sus reservas vigentes deben seguir dentro del nuevo
 * período: no se mueven solas. Se ejecuta dentro de la transacción de la reprogramación, con la
 * operación (y la actividad) ya bloqueadas; las reservas se leen con bloqueo tras sus recursos.
 */
class ValidarReservasEnPeriodo
{
    public function __construct(private BloquearReservas $bloquear) {}

    /** @param  Closure(): HasMany<Reserva, *>  $reservas */
    public function exigir(Closure $reservas, string $desde, string $hasta, string $entidad): void
    {
        [$inicio, $fin] = Reserva::limitesDeFechas($desde, $hasta);
        $fuera = $this->bloquear->vigentes($reservas)
            ->filter(fn (Reserva $r) => $r->inicio->lt($inicio) || $r->fin->gt($fin))
            ->sortBy('codigo')->pluck('codigo');

        if ($fuera->isNotEmpty()) {
            throw ValidationException::withMessages([
                'fecha_limite' => 'Las reservas de recursos '.$fuera->take(5)->implode(', ').($fuera->count() > 5 ? '…' : '')
                    ." quedarían fuera del nuevo período de la {$entidad}. Cancélalas o registra su devolución antes de cambiar las fechas.",
            ]);
        }
    }

    /** @param  Closure(): HasMany<Reserva, *>  $reservas */
    public function hayVigentes(Closure $reservas): bool
    {
        return $this->bloquear->vigentes($reservas)->isNotEmpty();
    }
}
