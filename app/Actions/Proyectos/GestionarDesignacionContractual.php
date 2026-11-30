<?php

namespace App\Actions\Proyectos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\FacultadContractual;
use App\Enums\Rol;
use App\Models\Area;
use App\Models\DesignacionContractual;
use App\Models\Proceso;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class GestionarDesignacionContractual
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    public function designar(User $actor, array $datos): DesignacionContractual
    {
        $v = Validator::make($datos, [
            'user_id' => ['required', 'integer', 'min:1'],
            'facultad' => ['required', Rule::enum(FacultadContractual::class)],
            'area_id' => ['required', 'integer', 'min:1'],
            'proceso_id' => ['nullable', 'integer', 'min:1'],
            'vigente_desde' => ['required', 'date_format:Y-m-d H:i:s'],
            'vigente_hasta' => ['required', 'date_format:Y-m-d H:i:s', 'after:vigente_desde'],
            'motivo' => ['required', 'string', 'min:10', 'max:500'],
        ])->validate();

        return DB::transaction(function () use ($actor, $v) {
            $this->autorizar($actor);
            $area = Area::query()->lockForUpdate()->findOrFail($v['area_id']);
            $usuario = User::query()->lockForUpdate()->findOrFail($v['user_id']);
            if (! $area->activo || ! $usuario->activo || $usuario->rolDefinido() !== Rol::Supervisor
                || ! $usuario->supervisaArea($area)) {
                throw ValidationException::withMessages(['user_id' => 'Se requiere un Supervisor activo a cargo del área.']);
            }
            $procesoId = isset($v['proceso_id']) ? (int) $v['proceso_id'] : null;
            if ($procesoId !== null) {
                $proceso = Proceso::query()->lockForUpdate()->findOrFail($procesoId);
                if (! $proceso->activo || (int) $proceso->area_id !== (int) $area->id
                    || ! $usuario->tieneProcesoAsignado($procesoId)) {
                    throw ValidationException::withMessages(['proceso_id' => 'El proceso no pertenece al área o al Supervisor.']);
                }
            }
            if (strtotime($v['vigente_desde']) < now()->subMinutes(5)->timestamp
                || strtotime($v['vigente_hasta']) <= now()->timestamp) {
                throw ValidationException::withMessages(['vigente_hasta' => 'La vigencia debe comenzar ahora o después y terminar en el futuro.']);
            }
            $clave = implode('|', [$usuario->id, $v['facultad'], $area->id, $procesoId ?? 'area']);
            if (DesignacionContractual::query()->where('clave_alcance', $clave)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['user_id' => 'Ya existe una designación activa con ese alcance.']);
            }
            $designacion = (new DesignacionContractual)->forceFill([
                'user_id' => $usuario->id, 'facultad' => $v['facultad'], 'area_id' => $area->id,
                'proceso_id' => $procesoId, 'clave_alcance' => $clave,
                'vigente_desde' => $v['vigente_desde'], 'vigente_hasta' => $v['vigente_hasta'], 'activa' => true,
            ]);
            $designacion->save();
            $designacion->eventos()->forceCreate([
                'actor_id' => $actor->id, 'accion' => 'designada', 'motivo' => trim($v['motivo']), 'created_at' => now(),
            ]);
            $this->auditoria->registrar('usuario.designacion_contractual_designada', $usuario,
                ['designacion_contractual'], $actor, ['designacion_id' => $designacion->id,
                    'facultad' => $v['facultad'], 'area_id' => $area->id, 'proceso_id' => $procesoId]);

            return $designacion;
        });
    }

    public function revocar(User $actor, DesignacionContractual $designacion, string $motivo): DesignacionContractual
    {
        if (mb_strlen(trim($motivo)) < 10 || mb_strlen($motivo) > 500) {
            throw ValidationException::withMessages(['motivo' => 'Indica un motivo de 10 a 500 caracteres.']);
        }

        return DB::transaction(function () use ($actor, $designacion, $motivo) {
            $this->autorizar($actor);
            $actual = DesignacionContractual::query()->whereKey($designacion->id)->lockForUpdate()->firstOrFail();
            if (! $actual->activa) {
                return $actual;
            }
            $actual->forceFill(['activa' => false, 'clave_alcance' => null, 'revocada_at' => now()])->save();
            $actual->eventos()->forceCreate([
                'actor_id' => $actor->id, 'accion' => 'revocada', 'motivo' => trim($motivo), 'created_at' => now(),
            ]);
            $this->auditoria->registrar('usuario.designacion_contractual_revocada', User::findOrFail($actual->user_id),
                ['designacion_contractual'], $actor, ['designacion_id' => $actual->id, 'activa' => false]);

            return $actual;
        });
    }

    private function autorizar(User $actor): void
    {
        if (! $actor->activo || $actor->rolDefinido() !== Rol::Administrador || ! $actor->tienePermiso('usuarios.administrar')) {
            throw new AuthorizationException('No puedes administrar designaciones contractuales.');
        }
    }
}
