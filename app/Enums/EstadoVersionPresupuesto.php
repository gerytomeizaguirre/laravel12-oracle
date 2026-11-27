<?php

namespace App\Enums;

/**
 * M10.1: estado de cada versión de un presupuesto. Solo el borrador es editable; presentar crea una solicitud de
 * autorización presupuestaria (M5.3) y su decisión fija el estado definitivo. Corregir una versión devuelta o
 * cambiar una aprobada exige una versión nueva (N+1); ninguna se borra ni se sobrescribe.
 */
enum EstadoVersionPresupuesto: string
{
    case Borrador = 'borrador';
    case Presentada = 'presentada';
    case Aprobada = 'aprobada';
    case Devuelta = 'devuelta';
    case Rechazada = 'rechazada';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Borrador => 'Borrador',
            self::Presentada => 'Presentada para autorización',
            self::Aprobada => 'Aprobada',
            self::Devuelta => 'Devuelta para corregir',
            self::Rechazada => 'Rechazada',
        };
    }

    /** Versión aún abierta: impide crear otra hasta que se decida. */
    public function abierta(): bool
    {
        return $this === self::Borrador || $this === self::Presentada;
    }

    public static function desdeDecision(EstadoSolicitudAutorizacion $decision): self
    {
        return match ($decision) {
            EstadoSolicitudAutorizacion::Aprobada => self::Aprobada,
            EstadoSolicitudAutorizacion::Devuelta => self::Devuelta,
            EstadoSolicitudAutorizacion::Rechazada => self::Rechazada,
            default => throw new \InvalidArgumentException('Decisión no aplicable a un presupuesto.'),
        };
    }

    public function clases(): string
    {
        return match ($this) {
            self::Aprobada => 'bg-teal-50 text-teal-800 ring-teal-200',
            self::Presentada => 'bg-blue-50 text-blue-800 ring-blue-200',
            self::Devuelta => 'bg-amber-50 text-amber-900 ring-amber-200',
            self::Rechazada => 'bg-red-50 text-red-800 ring-red-200',
            self::Borrador => 'bg-slate-100 text-slate-700 ring-slate-200',
        };
    }
}
