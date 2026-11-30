<?php

namespace App\Actions\Proyectos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Models\DesignacionContractual;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class RevocarDesignacionesContractuales
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    public function porUsuario(User $actor, User $usuario, string $causa): int
    {
        return $this->revocar($actor, DesignacionContractual::query()->where('user_id', $usuario->id), $causa);
    }

    public function porSalidaArea(User $actor, int $usuarioId, int $areaId): int
    {
        return $this->revocar($actor, DesignacionContractual::query()->where('user_id', $usuarioId)
            ->where('area_id', $areaId), 'Salida del área supervisada.');
    }

    public function porPerdidaProceso(User $actor, int $usuarioId, int $procesoId): int
    {
        return $this->revocar($actor, DesignacionContractual::query()->where('user_id', $usuarioId)
            ->where('proceso_id', $procesoId), 'Pérdida de acceso al proceso.');
    }

    private function revocar(User $actor, Builder $consulta, string $motivo): int
    {
        $total = 0;
        foreach ($consulta->where('activa', true)->orderBy('id')->lockForUpdate()->get() as $d) {
            $d->forceFill(['activa' => false, 'clave_alcance' => null, 'revocada_at' => now()])->save();
            $d->eventos()->forceCreate(['actor_id' => $actor->id, 'accion' => 'revocada',
                'motivo' => $motivo, 'created_at' => now()]);
            $this->auditoria->registrar('usuario.designacion_contractual_revocada', User::findOrFail($d->user_id),
                ['designacion_contractual'], $actor, ['designacion_id' => $d->id, 'activa' => false]);
            $total++;
        }

        return $total;
    }
}
