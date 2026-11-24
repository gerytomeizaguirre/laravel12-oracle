<?php

namespace App\Actions\Procesos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Models\Proceso;
use App\Models\Subarea;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class CambiarEstado
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    public function ejecutar(User $actor, Proceso|Subarea $ficha, bool $activo): void
    {
        DB::transaction(function () use ($actor, $ficha, $activo) {
            Gate::forUser($actor)->authorize('update', $ficha);
            $padre = $ficha instanceof Subarea ? Proceso::query()->lockForUpdate()->findOrFail($ficha->proceso_id) : null;
            $ficha = $ficha->newQuery()->lockForUpdate()->findOrFail($ficha->id);
            if ($activo && $padre && ! $padre->activo) {
                throw ValidationException::withMessages(['estado' => 'Activa primero el proceso.']);
            }
            if ($ficha->activo === $activo) {
                return;
            }
            $ficha->forceFill(['activo' => $activo])->save();
            $tipo = $ficha instanceof Proceso ? 'proceso' : 'subarea';
            $this->auditoria->registrarOrganizacion($tipo.($activo ? '.activado' : '.desactivado'), $ficha, $actor,
                ['activo'], ['activo' => ['antes' => ! $activo, 'despues' => $activo]]);
        });
    }
}
