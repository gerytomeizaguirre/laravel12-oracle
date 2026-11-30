<?php

namespace App\Models\Concerns;

use LogicException;

/**
 * Fase 5: registros que solo se insertan (versiones de plantilla, inspecciones y su contenido). La base de datos
 * aplica la misma regla con disparadores; el modelo la anticipa con un error claro.
 */
trait RegistroInmutable
{
    protected static function bootRegistroInmutable(): void
    {
        static::updating(fn () => throw new LogicException('Registro inmutable: no admite modificaciones.'));
        static::deleting(fn () => throw new LogicException('Registro inmutable: no admite eliminación.'));
    }
}
