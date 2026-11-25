<?php

namespace App\Enums;

/**
 * Estado de cada solicitud de autorización. Una solicitud recibe como máximo una decisión; corregir y reenviar
 * crea otra solicitud (nueva revisión). «Sustituida» marca una solicitud pendiente reemplazada por otra
 * porque el alcance cambió antes de decidirla. Ninguna se borra.
 */
enum EstadoSolicitudAutorizacion: string
{
    case Pendiente = 'pendiente';
    case Aprobada = 'aprobada';
    case Rechazada = 'rechazada';
    case Devuelta = 'devuelta';
    case Sustituida = 'sustituida';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Pendiente => 'Pendiente de decisión',
            self::Aprobada => 'Aprobada',
            self::Rechazada => 'Rechazada',
            self::Devuelta => 'Devuelta para corregir',
            self::Sustituida => 'Sustituida por una nueva solicitud',
        };
    }

    /** Resultados que puede elegir un aprobador. */
    public static function decisiones(): array
    {
        return [self::Aprobada, self::Devuelta, self::Rechazada];
    }

    /** Rechazar y devolver exigen motivo; aprobar admite una observación opcional. */
    public function exigeMotivo(): bool
    {
        return $this === self::Rechazada || $this === self::Devuelta;
    }
}
