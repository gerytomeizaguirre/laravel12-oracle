<?php

namespace App\Actions\Procesos;

use App\Actions\Presupuestos\RevocarDesignacionesEconomicas;
use App\Actions\Proyectos\RevocarDesignacionesContractuales;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Models\Proceso;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class CambiarAcceso
{
    public function __construct(private RegistrarAuditoria $auditoria, private RevocarDesignacionesEconomicas $designaciones,
        private RevocarDesignacionesContractuales $designacionesContractuales) {}

    public function ejecutar(User $actor, Proceso $proceso, User $usuario, bool $activo): void
    {
        DB::transaction(function () use ($actor, $proceso, $usuario, $activo) {
            Gate::forUser($actor)->authorize('update', $proceso);
            $proceso = Proceso::query()->lockForUpdate()->findOrFail($proceso->id);
            $usuario = User::query()->lockForUpdate()->findOrFail($usuario->id);
            if ($activo && ! $usuario->puedeAcceder()) {
                throw ValidationException::withMessages(['usuario_id' => 'Selecciona una cuenta activa con rol válido.']);
            }
            $anterior = $proceso->usuarios()->where('users.id', $usuario->id)->first();
            abort_if(! $activo && ! $anterior, 404);
            if ($anterior && (bool) $anterior->pivot->activo === $activo) {
                return;
            }
            // No detach: conservar la relación y su fecha de alta al revocar/reactivar.
            $proceso->usuarios()->syncWithoutDetaching([$usuario->id => ['activo' => $activo]]);
            $this->auditoria->registrarOrganizacion($activo ? 'proceso.acceso_concedido' : 'proceso.acceso_revocado', $proceso, $actor,
                ['accesos'], ['usuario_id' => ['antes' => null, 'despues' => $usuario->id],
                    'acceso_activo' => ['antes' => $anterior ? (bool) $anterior->pivot->activo : null, 'despues' => $activo]]);
            // D11 (causa 4): revocar el acceso revoca las designaciones ordinarias limitadas a ese proceso. Conceder
            // de nuevo el acceso no las reactiva.
            if (! $activo) {
                $this->designaciones->porPerdidaProceso($actor, (int) $usuario->id, (int) $proceso->id);
                $this->designacionesContractuales->porPerdidaProceso($actor, (int) $usuario->id, (int) $proceso->id);
            }
        });
    }
}
