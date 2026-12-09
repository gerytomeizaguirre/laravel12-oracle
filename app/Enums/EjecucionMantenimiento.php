<?php

namespace App\Enums;

/** Quién ejecutó un mantenimiento cerrado, según sus tareas: personal interno, empresa externa o ambos. */
enum EjecucionMantenimiento: string
{
    case Interna = 'interna';
    case Externa = 'externa';
    case Mixta = 'mixta';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Interna => 'Personal interno',
            self::Externa => 'Empresa externa',
            self::Mixta => 'Mixta',
        };
    }

    /** @param iterable<string> $ejecutores valores de tareas_trabajo.ejecutor ('propio' | 'contratista') */
    public static function desdeEjecutores(iterable $ejecutores): ?self
    {
        $tipos = [];
        foreach ($ejecutores as $e) {
            $tipos[$e === 'contratista' ? 'externa' : 'interna'] = true;
        }

        return match (true) {
            $tipos === [] => null,
            count($tipos) === 2 => self::Mixta,
            isset($tipos['externa']) => self::Externa,
            default => self::Interna,
        };
    }
}
