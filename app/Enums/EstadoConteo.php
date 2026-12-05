<?php

namespace App\Enums;

/** Inventario, etapa 2: conteo físico. Se abre con la existencia del sistema, se cuenta, se presenta y lo aprueba otra persona. */
enum EstadoConteo: string
{
    case Abierto = 'abierto';
    case Presentado = 'presentado';
    case Aprobado = 'aprobado';
    case Anulado = 'anulado';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Abierto => 'En conteo',
            self::Presentado => 'Por aprobar',
            self::Aprobado => 'Aprobado (ajustado)',
            self::Anulado => 'Anulado',
        };
    }

    public function clase(): string
    {
        return match ($this) {
            self::Abierto => 'bg-sky-100 text-sky-900',
            self::Presentado => 'bg-amber-100 text-amber-900',
            self::Aprobado => 'bg-teal-100 text-teal-900',
            self::Anulado => 'bg-slate-100 text-slate-700',
        };
    }

    public function vigente(): bool
    {
        return $this === self::Abierto || $this === self::Presentado;
    }

    /** @return list<string> */
    public static function valores(): array
    {
        return array_column(self::cases(), 'value');
    }
}
