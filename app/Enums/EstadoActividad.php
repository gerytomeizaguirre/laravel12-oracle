<?php

namespace App\Enums;

/**
 * Ciclo de vida de una actividad (ARQUITECTURA_SIGO.md): pendiente → en ejecución → completada;
 * cancelada con motivo desde cualquier estado no terminal. Los estados terminales no se reactivan.
 */
enum EstadoActividad: string
{
    case Pendiente = 'pendiente';
    case EnEjecucion = 'en_ejecucion';
    case Completada = 'completada';
    case Cancelada = 'cancelada';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Pendiente => 'Pendiente',
            self::EnEjecucion => 'En ejecución',
            self::Completada => 'Completada',
            self::Cancelada => 'Cancelada',
        };
    }

    public function terminal(): bool
    {
        return $this === self::Completada || $this === self::Cancelada;
    }

    /** @return list<self> */
    public function siguientes(): array
    {
        return match ($this) {
            self::Pendiente => [self::EnEjecucion, self::Cancelada],
            self::EnEjecucion => [self::Completada, self::Cancelada],
            self::Completada, self::Cancelada => [],
        };
    }

    public function puedePasarA(self $destino): bool
    {
        return in_array($destino, $this->siguientes(), true);
    }

    /** Solo cancelar exige motivo. */
    public function requiereMotivo(self $destino): bool
    {
        return $destino === self::Cancelada;
    }

    /** Cambiar fechas exige justificación cuando el trabajo ya comenzó; las terminales no se reprograman. */
    public function reprogramarRequiereMotivo(): bool
    {
        return $this === self::EnEjecucion;
    }

    public function accionHacia(self $destino): string
    {
        return match ($destino) {
            self::EnEjecucion => 'Iniciar actividad',
            self::Completada => 'Marcar como completada',
            self::Cancelada => 'Cancelar actividad',
            self::Pendiente => 'Pendiente',
        };
    }

    /** @return list<string> */
    public static function valoresNoTerminales(): array
    {
        return [self::Pendiente->value, self::EnEjecucion->value];
    }

    /** @return list<string> */
    public static function valores(): array
    {
        return array_column(self::cases(), 'value');
    }
}
