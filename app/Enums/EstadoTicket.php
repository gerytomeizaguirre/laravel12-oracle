<?php

namespace App\Enums;

/** Estados del ticket (versión reducida). Lo resuelve el cierre de su correctivo; lo descarta el Supervisor con motivo. */
enum EstadoTicket: string
{
    case Registrado = 'registrado';
    case EnEvaluacion = 'en_evaluacion';
    case ConMantenimiento = 'con_mantenimiento';
    case Resuelto = 'resuelto';
    case Descartado = 'descartado';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Registrado => 'Registrado',
            self::EnEvaluacion => 'En evaluación',
            self::ConMantenimiento => 'Con mantenimiento',
            self::Resuelto => 'Resuelto',
            self::Descartado => 'Descartado',
        };
    }

    /** El Supervisor aún decide: generar el correctivo o descartar. */
    public function pendienteDeDecision(): bool
    {
        return $this === self::Registrado || $this === self::EnEvaluacion;
    }

    public function terminal(): bool
    {
        return $this === self::Resuelto || $this === self::Descartado;
    }

    public function clase(): string
    {
        return match ($this) {
            self::Registrado => 'etiqueta-info',
            self::EnEvaluacion, self::ConMantenimiento => 'etiqueta-aviso',
            self::Resuelto => 'etiqueta-exito',
            self::Descartado => 'etiqueta-neutra',
        };
    }
}
