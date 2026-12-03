<?php

namespace App\Enums;

enum TipoMantenimiento: string
{
    case Preventivo = 'preventivo';
    case Correctivo = 'correctivo';
    case Predictivo = 'predictivo';

    public function etiqueta(): string
    {
        return ucfirst($this->value);
    }

    /** Fase 2: explicación breve que se muestra al elegir el tipo del nuevo mantenimiento. */
    public function descripcion(): string
    {
        return match ($this) {
            self::Preventivo => 'Trabajo planificado que se repite según una periodicidad para evitar fallas (revisiones, limpiezas, ajustes).',
            self::Correctivo => 'Reparación de una falla o avería ya ocurrida para devolver el activo a su funcionamiento normal.',
            self::Predictivo => 'Intervención anticipada a partir de mediciones y tendencias del activo. La predicción del sistema es solo informativa: la decisión es del Supervisor.',
        };
    }

    public function icono(): string
    {
        return match ($this) {
            self::Preventivo => 'calendario',
            self::Correctivo => 'mantenimiento',
            self::Predictivo => 'reportes',
        };
    }
}
