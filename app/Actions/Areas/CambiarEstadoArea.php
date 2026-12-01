<?php

namespace App\Actions\Areas;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Models\Area;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class CambiarEstadoArea
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    public function ejecutar(User $actor, Area $area, bool $activo, ?string $motivo = null): Area
    {
        return DB::transaction(function () use ($actor, $area, $activo, $motivo) {
            $area = Area::query()->lockForUpdate()->findOrFail($area->getKey());
            Gate::forUser($actor)->authorize('cambiarEstado', $area);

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

            $motivo = trim((string) $motivo);
            if (mb_strlen($motivo) < 10 || mb_strlen($motivo) > 1000) {
                throw ValidationException::withMessages(['motivo' => 'Explica el cambio de estado en 10 a 1,000 caracteres.']);
            }

            $area->forceFill(['activo' => $activo])->save();
            $this->auditoria->registrarArea($activo ? 'area.activada' : 'area.desactivada', $area, $actor, ['activo', 'motivo'], [
                'activo' => ['antes' => ! $activo, 'despues' => $activo],
                'motivo' => $motivo,
            ]);

            return $area;
        });
    }
}
