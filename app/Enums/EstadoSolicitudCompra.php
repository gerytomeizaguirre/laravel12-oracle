<?php

namespace App\Enums;

/** Adquisiciones: ciclo de una solicitud de compra (necesidad de un área y proceso). */
enum EstadoSolicitudCompra: string
{
    case Enviada = 'enviada';
    case Devuelta = 'devuelta';
    case Aprobada = 'aprobada';
    case Rechazada = 'rechazada';
    case Atendida = 'atendida';
    case Cancelada = 'cancelada';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Enviada => 'Pendiente de aprobación',
            self::Devuelta => 'Devuelta para corregir',
            self::Aprobada => 'Aprobada',
            self::Rechazada => 'Rechazada',
            self::Atendida => 'Atendida con orden de compra',
            self::Cancelada => 'Cancelada',
        };
    }

    public function clase(): string
    {
        return match ($this) {
            self::Enviada => 'bg-amber-100 text-amber-900',
            self::Devuelta => 'bg-orange-100 text-orange-900',
            self::Aprobada => 'bg-blue-100 text-blue-900',
            self::Atendida => 'bg-teal-50 text-teal-800',
            self::Rechazada, self::Cancelada => 'bg-slate-100 text-slate-700',
        };
    }

    /** El solicitante puede corregirla o cancelarla. */
    public function editable(): bool
    {
        return $this === self::Enviada || $this === self::Devuelta;
    }

    /** @return list<string> */
    public static function valores(): array
    {
        return array_column(self::cases(), 'value');
    }
}
