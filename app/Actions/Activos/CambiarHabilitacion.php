<?php

namespace App\Actions\Activos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Models\Activo;
use App\Models\Proceso;
use App\Models\Subarea;
use App\Models\TipoActivo;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Activa o desactiva administrativamente un tipo o un activo. Nunca borra: los activos conservan su
 * tipo, proceso y subárea. No modifica el estado técnico (un equipo averiado puede seguir activo).
 */
class CambiarHabilitacion
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    public function ejecutar(User $actor, TipoActivo|Activo $ficha, bool $activo): void
    {
        DB::transaction(function () use ($actor, $ficha, $activo) {
            Gate::forUser($actor)->authorize('update', $ficha);
            $ficha = $ficha->newQuery()->lockForUpdate()->findOrFail($ficha->id);
            if ($activo && $ficha instanceof Activo) {
                $proceso = Proceso::query()->lockForUpdate()->findOrFail($ficha->proceso_id);
                $subarea = $ficha->subarea_id ? Subarea::query()->lockForUpdate()->findOrFail($ficha->subarea_id) : null;
                if (! $proceso->activo || ($subarea && ! $subarea->activo)) {
                    throw ValidationException::withMessages(['estado' => 'Activa primero el proceso y la subárea del activo, o cámbialo a uno vigente desde Editar.']);
                }
            }
            if ($ficha->activo === $activo) {
                return;
            }
            $ficha->forceFill(['activo' => $activo])->save();
            $tipo = $ficha instanceof TipoActivo ? 'tipo_activo' : 'activo';
            $this->auditoria->registrarActivos($tipo.($activo ? '.activado' : '.desactivado'), $ficha, $actor,
                ['activo'], ['activo' => ['antes' => ! $activo, 'despues' => $activo]]);
        });
    }
}
