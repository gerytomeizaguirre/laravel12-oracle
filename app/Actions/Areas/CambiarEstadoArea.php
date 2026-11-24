<?php

namespace App\Actions\Areas;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Models\Area;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CambiarEstadoArea
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    public function ejecutar(User $actor, Area $area, bool $activo): Area
    {
        return DB::transaction(function () use ($actor, $area, $activo) {
            $area = Area::query()->lockForUpdate()->findOrFail($area->getKey());

            if ($area->activo === $activo) {
                return $area;
            }

            if (! $activo) {
                // Relaciones dependientes: integrantes activos y operaciones no terminales del área.
                $integrantes = $area->integrantes()->where('activo', true)->lockForUpdate()->count();
                if ($integrantes > 0) {
                    throw ValidationException::withMessages([
                        'estado' => "No se puede desactivar el área: tiene {$integrantes} integrante(s) activo(s). Reasígnalos a otra área o desactiva sus cuentas primero.",
                    ]);
                }

                $operaciones = $area->operaciones()->noTerminales()->lockForUpdate()->count();
                if ($operaciones > 0) {
                    throw ValidationException::withMessages([
                        'estado' => "No se puede desactivar el área: tiene {$operaciones} operación(es) sin finalizar ni cancelar. Ciérralas o cancélalas primero.",
                    ]);
                }
            }

            $area->forceFill(['activo' => $activo])->save();
            $this->auditoria->registrarArea($activo ? 'area.activada' : 'area.desactivada', $area, $actor, ['activo'], [
                'activo' => ['antes' => ! $activo, 'despues' => $activo],
            ]);

            return $area;
        });
    }
}
