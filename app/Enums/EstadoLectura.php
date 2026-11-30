<?php

namespace App\Enums;

/**
 * D-03 §2.3–2.4. Solo una lectura válida produce efectos (programación por uso y alertas de condición).
 * «Corregida» identifica la lectura original sustituida por una corrección; se conserva sin cambios de valor.
 * CR-1: «Devuelta» la decide el revisor independiente para que el autor (o un Supervisor del proceso) registre una
 * corrección vinculada; no produce efectos y la corrección hereda la obligación de revisión independiente.
 */
enum EstadoLectura: string
{
    case Valida = 'valida';
    case EnRevision = 'en_revision';
    case Rechazada = 'rechazada';
    case Corregida = 'corregida';
    case Devuelta = 'devuelta';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Valida => 'Válida',
            self::EnRevision => 'Pendiente de revisión',
            self::Rechazada => 'Rechazada',
            self::Corregida => 'Corregida (sustituida)',
            self::Devuelta => 'Devuelta para corrección',
        };
    }
}
