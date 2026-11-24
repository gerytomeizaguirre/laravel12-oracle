<?php

namespace App\Enums;

/**
 * Reservada → en uso → liberada; reservada → cancelada con motivo (ARQUITECTURA_SIGO.md).
 * Una reserva en uso se libera, no se cancela; los estados terminales no se reactivan.
 */
enum EstadoReserva: string
{
    case Reservada = 'reservada';
    case EnUso = 'en_uso';
    case Liberada = 'liberada';
    case Cancelada = 'cancelada';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Reservada => 'Reservada',
            self::EnUso => 'En uso',
            self::Liberada => 'Liberada',
            self::Cancelada => 'Cancelada',
        };
    }

    public function terminal(): bool
    {
        return $this === self::Liberada || $this === self::Cancelada;
    }

    /** Estados que ocupan capacidad del recurso. */
    public function ocupa(): bool
    {
        return ! $this->terminal();
    }

    /** @return list<self> */
    public function siguientes(): array
    {
        return match ($this) {
            self::Reservada => [self::EnUso, self::Cancelada],
            self::EnUso => [self::Liberada],
            self::Liberada, self::Cancelada => [],
        };
    }

    public function puedePasarA(self $destino): bool
    {
        return in_array($destino, $this->siguientes(), true);
    }

    /** @return list<string> */
    public static function valoresVigentes(): array
    {
        return [self::Reservada->value, self::EnUso->value];
    }

    /** @return list<string> */
    public static function valores(): array
    {
        return array_column(self::cases(), 'value');
    }
}
