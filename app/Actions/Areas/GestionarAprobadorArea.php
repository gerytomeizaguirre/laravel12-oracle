<?php

namespace App\Actions\Areas;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\Rol;
use App\Models\Area;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * M5.3: designación explícita de aprobadores técnicos de órdenes por área. «Aprobador» es una capacidad,
 * no un rol (ARQUITECTURA §7): solo se designan supervisores activos a cargo del área. Revocar desactiva la
 * designación sin borrarla; volver a designar la reactiva. Ambas acciones quedan en la bitácora del área.
 */
class GestionarAprobadorArea
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    public function designar(User $actor, Area $area, int $usuarioId): void
    {
        DB::transaction(function () use ($actor, $area, $usuarioId) {
            $area = Area::query()->lockForUpdate()->findOrFail($area->getKey());
            Gate::forUser($actor)->authorize('gestionarAprobadores', $area);
            $usuario = User::query()->lockForUpdate()->find($usuarioId);
            if ($usuario === null || ! $usuario->activo || $usuario->rol !== Rol::Supervisor->value || ! $usuario->supervisaArea($area)) {
                throw ValidationException::withMessages(['user_id' => 'Solo puede designarse a un supervisor activo a cargo de esta área.']);
            }

            $actual = DB::table('aprobadores_area')->where('area_id', $area->id)->where('user_id', $usuario->id)->lockForUpdate()->first();
            if ($actual?->activo) {
                throw ValidationException::withMessages(['user_id' => "{$usuario->name} ya es aprobador técnico de esta área."]);
            }
            if ($actual === null) {
                $area->aprobadores()->attach($usuario->id, ['activo' => true, 'designado_por_id' => $actor->id]);
            } else {
                $area->aprobadores()->updateExistingPivot($usuario->id, ['activo' => true, 'designado_por_id' => $actor->id, 'revocado_por_id' => null, 'revocado_at' => null]);
            }

            $this->auditoria->registrarArea('area.aprobador_designado', $area, $actor, ['aprobadores'], [
                'aprobador_id' => $usuario->id, 'aprobador_activo' => ['antes' => false, 'despues' => true],
            ], $usuario);
        });
    }

    /**
     * Al retirar supervisores del área (edición del área, cambio de rol o desactivación de la cuenta) sus
     * designaciones vigentes se revocan: volver a asignarlos al área no reactiva la capacidad por sí solo.
     * Se ejecuta dentro de la transacción de quien retira.
     *
     * @param  list<int>  $retirados
     */
    public function revocarPorRetiro(User $actor, Area $area, array $retirados): void
    {
        if ($retirados === []) {
            return;
        }
        $vigentes = DB::table('aprobadores_area')->where('area_id', $area->id)->whereIn('user_id', $retirados)->where('activo', true)
            ->lockForUpdate()->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        foreach ($vigentes as $usuarioId) {
            $area->aprobadores()->updateExistingPivot($usuarioId, ['activo' => false, 'revocado_por_id' => $actor->id, 'revocado_at' => now()]);
            $this->auditoria->registrarArea('area.aprobador_revocado', $area, $actor, ['aprobadores'], [
                'aprobador_id' => $usuarioId, 'aprobador_activo' => ['antes' => true, 'despues' => false],
            ], User::query()->find($usuarioId));
        }
    }

    public function revocar(User $actor, Area $area, User $usuario): void
    {
        DB::transaction(function () use ($actor, $area, $usuario) {
            $area = Area::query()->lockForUpdate()->findOrFail($area->getKey());
            Gate::forUser($actor)->authorize('gestionarAprobadores', $area);
            $actual = DB::table('aprobadores_area')->where('area_id', $area->id)->where('user_id', $usuario->id)->lockForUpdate()->first();
            if (! $actual?->activo) {
                throw ValidationException::withMessages(['user_id' => "{$usuario->name} no tiene una designación vigente como aprobador de esta área."]);
            }
            $area->aprobadores()->updateExistingPivot($usuario->id, ['activo' => false, 'revocado_por_id' => $actor->id, 'revocado_at' => now()]);

            $this->auditoria->registrarArea('area.aprobador_revocado', $area, $actor, ['aprobadores'], [
                'aprobador_id' => $usuario->id, 'aprobador_activo' => ['antes' => true, 'despues' => false],
            ], $usuario);
        });
    }
}
