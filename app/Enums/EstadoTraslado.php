<?php

namespace App\Enums;

/** Inventario, etapa 2: traslado entre materiales. La salida se registra al enviar; la entrada, al recibir o al cancelar. */
enum EstadoTraslado: string
{
    case EnTransito = 'en_transito';
    case Recibido = 'recibido';
    case Cancelado = 'cancelado';

    public function etiqueta(): string
    {
        return match ($this) {
            self::EnTransito => 'En tránsito',
            self::Recibido => 'Recibido',
            self::Cancelado => 'Cancelado',
        };
    }

    public function clase(): string
    {
        return match ($this) {
            self::EnTransito => 'bg-amber-100 text-amber-900',
            self::Recibido => 'bg-teal-100 text-teal-900',
            self::Cancelado => 'bg-slate-100 text-slate-700',
        };
    }

    /** @return list<string> */
    public static function valores(): array
    {
        return array_column(self::cases(), 'value');
    }
}
