<?php

namespace App\Queries\Inspecciones;

use App\Enums\ResultadoInspeccion;
use App\Models\Inspeccion;
use App\Models\Mantenimiento;
use App\Models\PlantillaInspeccion;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Permiso de trabajo (D-36 provisional; docs/PERMISO_TRABAJO.md). Un mantenimiento lo requiere si existe una plantilla de
 * inspección activa marcada como permiso de trabajo para el tipo de su activo. Se cumple con una inspección de esa
 * plantilla vinculada al mantenimiento cuyo resultado más reciente es conforme. Solo consulta.
 */
class PermisoTrabajo
{
    public static function plantillaPara(Mantenimiento $mantenimiento): ?PlantillaInspeccion
    {
        $tipo = $mantenimiento->activo()->value('tipo_activo_id');

        return $tipo === null ? null : PlantillaInspeccion::query()->where('activa', true)->where('permiso_trabajo', true)
            ->where('tipo_activo_id', $tipo)->orderBy('codigo')->first();
    }

    /** @return array{requerido: bool, plantilla: ?PlantillaInspeccion, inspeccion: ?Inspeccion, cumple: bool} */
    public static function estado(Mantenimiento $mantenimiento): array
    {
        $plantilla = self::plantillaPara($mantenimiento);
        if ($plantilla === null) {
            return ['requerido' => false, 'plantilla' => null, 'inspeccion' => null, 'cumple' => true];
        }
        $inspeccion = Inspeccion::query()->whereIn('id', DB::table('inspecciones_mantenimiento')->where('mantenimiento_id', $mantenimiento->id)->select('inspeccion_id'))
            ->where('plantilla_inspeccion_id', $plantilla->id)
            ->with('inspector:id,name')->latest('firmada_at')->latest('id')->first();

        return ['requerido' => true, 'plantilla' => $plantilla, 'inspeccion' => $inspeccion,
            'cumple' => $inspeccion !== null && $inspeccion->resultado === ResultadoInspeccion::Conforme];
    }

    public static function exigir(Mantenimiento $mantenimiento): void
    {
        $estado = self::estado($mantenimiento);
        if (! $estado['cumple']) {
            $nombre = $estado['plantilla']?->codigo;
            throw ValidationException::withMessages(['estado' => $estado['inspeccion'] === null
                ? "Falta el permiso de trabajo: registra la inspección «{$nombre}» vinculada a este mantenimiento antes de iniciar."
                : "El último permiso de trabajo («{$nombre}») no es conforme: corrige lo observado y registra uno nuevo antes de iniciar."]);
        }
    }
}
