<?php

namespace App\Enums;

/**
 * Ciclo de vida de una operación (ARQUITECTURA_SIGO.md): borrador → planificada → en ejecución →
 * en revisión → finalizada; cancelada como salida con motivo desde cualquier estado no terminal.
 * En revisión puede regresar a ejecución con motivo. Los estados terminales no se reactivan.
 */
enum EstadoOperacion: string
{
    case Borrador = 'borrador';
    case Planificada = 'planificada';
    case EnEjecucion = 'en_ejecucion';
    case EnRevision = 'en_revision';
    case Finalizada = 'finalizada';
    case Cancelada = 'cancelada';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Borrador => 'Borrador',
            self::Planificada => 'Planificada',
            self::EnEjecucion => 'En ejecución',
            self::EnRevision => 'En revisión',
            self::Finalizada => 'Finalizada',
            self::Cancelada => 'Cancelada',
        };
    }

    public function terminal(): bool
    {
        return $this === self::Finalizada || $this === self::Cancelada;
    }

    /** @return list<self> */
    public function siguientes(): array
    {
        return match ($this) {
            self::Borrador => [self::Planificada, self::Cancelada],
            self::Planificada => [self::EnEjecucion, self::Cancelada],
            self::EnEjecucion => [self::EnRevision, self::Cancelada],
            self::EnRevision => [self::Finalizada, self::EnEjecucion, self::Cancelada],
            self::Finalizada, self::Cancelada => [],
        };
    }

    public function puedePasarA(self $destino): bool
    {
        return in_array($destino, $this->siguientes(), true);
    }

    /** Cancelar y devolver de revisión a ejecución exigen un motivo que queda en el historial. */
    public function requiereMotivo(self $destino): bool
    {
        return $destino === self::Cancelada || ($this === self::EnRevision && $destino === self::EnEjecucion);
    }

    /** Cambiar fechas con el trabajo iniciado (en ejecución o en revisión) exige motivo. */
    public function reprogramarRequiereMotivo(): bool
    {
        return $this === self::EnEjecucion || $this === self::EnRevision;
    }

    /** Texto del botón que provoca la transición desde este estado. */
    public function accionHacia(self $destino): string
    {
        return match (true) {
            $destino === self::Planificada => 'Planificar',
            $destino === self::EnEjecucion && $this === self::EnRevision => 'Devolver a ejecución',
            $destino === self::EnEjecucion => 'Iniciar ejecución',
            $destino === self::EnRevision => 'Enviar a revisión',
            $destino === self::Finalizada => 'Finalizar operación',
            $destino === self::Cancelada => 'Cancelar operación',
            default => $destino->etiqueta(),
        };
    }

    /** @return list<string> */
    public static function valoresNoTerminales(): array
    {
        return array_values(array_map(
            fn (self $estado) => $estado->value,
            array_filter(self::cases(), fn (self $estado) => ! $estado->terminal()),
        ));
    }

    /** @return list<string> */
    public static function valores(): array
    {
        return array_column(self::cases(), 'value');
    }
}
