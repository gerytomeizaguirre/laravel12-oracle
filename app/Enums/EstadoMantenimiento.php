<?php

namespace App\Enums;

/**
 * Ciclo del mantenimiento (versión reducida): Planificado → Aprobado → En ejecución → En revisión → Cerrado, o
 * Cancelado con motivo. Los valores guardados «programado» y «finalizado» se conservan para Planificado y Cerrado.
 * El cierre solo ocurre con una revisión de calidad conforme; una revisión no conforme devuelve a ejecución.
 */
enum EstadoMantenimiento: string
{
    case Programado = 'programado';
    case Aprobado = 'aprobado';
    case EnEjecucion = 'en_ejecucion';
    case EnRevision = 'en_revision';
    case Finalizado = 'finalizado';
    case Cancelado = 'cancelado';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Programado => 'Planificado',
            self::Aprobado => 'Aprobado',
            self::EnEjecucion => 'En ejecución',
            self::EnRevision => 'En revisión',
            self::Finalizado => 'Cerrado',
            self::Cancelado => 'Cancelado',
        };
    }

    /**
     * Transiciones que se piden con «Cambiar estado». Cerrar o devolver a ejecución desde En revisión se hace con la
     * revisión de calidad. @return list<self>
     */
    public function siguientes(): array
    {
        return match ($this) {
            self::Programado => [self::Aprobado, self::Cancelado],
            self::Aprobado => [self::EnEjecucion, self::Cancelado],
            self::EnEjecucion => [self::EnRevision, self::Cancelado],
            self::EnRevision => [self::Cancelado],
            self::Finalizado, self::Cancelado => [],
        };
    }

    /**
     * Pendientes: aún por ejecutar o en ejecución (planificado, aprobado o en ejecución). Lo que el Supervisor programa
     * nace aprobado, así que «pendiente» nunca puede limitarse a planificado. @return list<string>
     */
    public static function pendientes(): array
    {
        return [self::Programado->value, self::Aprobado->value, self::EnEjecucion->value];
    }

    /** No ha comenzado la ejecución: todavía se puede editar su programación o eliminar. */
    public function sinIniciar(): bool
    {
        return $this === self::Programado || $this === self::Aprobado;
    }

    public function cerrado(): bool
    {
        return $this === self::Finalizado || $this === self::Cancelado;
    }

    /** Los operadores solo registran avance mientras el trabajo está aprobado o en ejecución. */
    public function admiteAvance(): bool
    {
        return $this === self::Aprobado || $this === self::EnEjecucion;
    }
}
