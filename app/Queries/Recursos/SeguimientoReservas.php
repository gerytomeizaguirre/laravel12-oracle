<?php

namespace App\Queries\Recursos;

use App\Enums\EstadoReserva;
use App\Models\Reserva;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * M9.3: clasificación de reservas para avisos de seguimiento, calculada al consultar con datos reales
 * (sin cron ni Scheduler, sin penalizaciones). Ninguna clase cambia estados: solo informa.
 */
class SeguimientoReservas
{
    /** Horizonte de «próxima a comenzar». */
    public const HORAS_PROXIMAS = 24;

    public const CLASES = [
        'proximas' => 'Próximas a comenzar (24 h)',
        'vigentes' => 'En período, sin entregar',
        'terminadas_sin_entrega' => 'Terminadas sin entrega',
        'en_plazo' => 'Entregadas dentro del período',
        'vencidas' => 'Entregadas con plazo vencido',
        'parciales' => 'Con devolución parcial',
        'devueltas' => 'Devueltas y liberadas',
    ];

    public function clase(Reserva $reserva, ?CarbonInterface $ahora = null): ?string
    {
        $ahora ??= CarbonImmutable::now();

        return match ($reserva->estado) {
            EstadoReserva::Reservada => match (true) {
                $reserva->fin->lte($ahora) => 'terminadas_sin_entrega',
                $reserva->inicio->lte($ahora) => 'vigentes',
                $reserva->inicio->lte(CarbonImmutable::instance($ahora)->addHours(self::HORAS_PROXIMAS)) => 'proximas',
                default => null,
            },
            EstadoReserva::EnUso => $reserva->usoVencido($ahora) ? 'vencidas' : 'en_plazo',
            EstadoReserva::Liberada => 'devueltas',
            EstadoReserva::Cancelada => null,
        };
    }

    /**
     * Recuento por clase (una reserva en uso con devolución parcial cuenta además como «parcial»).
     *
     * @param  Collection<int, Reserva>  $reservas
     * @return array<string, int>
     */
    public function resumen(Collection $reservas, ?CarbonInterface $ahora = null): array
    {
        $conteo = array_fill_keys(array_keys(self::CLASES), 0);
        foreach ($reservas as $reserva) {
            if ($clase = $this->clase($reserva, $ahora)) {
                $conteo[$clase]++;
            }
            if ($reserva->devolucionParcial()) {
                $conteo['parciales']++;
            }
        }

        return $conteo;
    }
}
