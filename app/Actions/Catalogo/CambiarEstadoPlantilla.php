<?php

namespace App\Actions\Catalogo;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Models\CatalogoActividad;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Activa o desactiva una plantilla. Desactivar conserva versiones, criterios y reglas de aplicabilidad
 * (historial) y solo impide ofrecerla para nuevas asignaciones o configuraciones.
 */
class CambiarEstadoPlantilla
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    public function ejecutar(User $actor, CatalogoActividad $plantilla, bool $activo): void
    {
        DB::transaction(function () use ($actor, $plantilla, $activo) {
            Gate::forUser($actor)->authorize('update', $plantilla);
            $plantilla = CatalogoActividad::query()->lockForUpdate()->findOrFail($plantilla->id);
            if ($plantilla->activo === $activo) {
                return;
            }
            $plantilla->forceFill(['activo' => $activo])->save();
            $this->auditoria->registrarCatalogo($activo ? 'catalogo_actividad.activada' : 'catalogo_actividad.desactivada', $plantilla, $actor,
                ['activo'], ['activo' => ['antes' => ! $activo, 'despues' => $activo]]);
        });
    }
}
