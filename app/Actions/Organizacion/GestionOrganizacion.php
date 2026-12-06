<?php

namespace App\Actions\Organizacion;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\Rol;
use App\Models\InfraestructuraCritica;
use App\Models\SustitucionSupervisor;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Versión reducida, etapa 1: designaciones del Administrador. Supervisor titular de cada infraestructura (uno solo),
 * infraestructura base de cada operador (una sola) y Supervisor financiero (designación exclusiva: quien la tiene no
 * es titular ni sustituto de ninguna infraestructura). Cada cambio queda en la auditoría.
 */
class GestionOrganizacion
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    public function designarSupervisor(User $actor, InfraestructuraCritica $infraestructura, int $supervisorId): void
    {
        $this->exigirAdministrador($actor);
        DB::transaction(function () use ($actor, $infraestructura, $supervisorId) {
            $infraestructura = InfraestructuraCritica::query()->lockForUpdate()->findOrFail($infraestructura->id);
            $supervisor = User::query()->lockForUpdate()->find($supervisorId);
            if ($supervisor === null || ! $supervisor->activo || $supervisor->rol !== Rol::Supervisor->value) {
                throw ValidationException::withMessages(['supervisor_id' => 'El responsable debe ser un Supervisor activo.']);
            }
            if ($supervisor->supervisor_financiero) {
                throw ValidationException::withMessages(['supervisor_id' => 'El Supervisor financiero no puede ser responsable de una infraestructura.']);
            }
            $anterior = $infraestructura->supervisor_id;
            if ((int) $anterior === $supervisor->id) {
                return;
            }
            $infraestructura->forceFill(['supervisor_id' => $supervisor->id])->save();
            $this->auditoria->registrarOrganizacionInfraestructura('infraestructura.responsable_designado', 'responsable_infraestructura',
                $infraestructura->id, $actor, $supervisor, ['supervisor_id'], ['supervisor_id' => ['antes' => $anterior, 'despues' => $supervisor->id]]);
        });
    }

    public function asignarBase(User $actor, User $operador, ?int $infraestructuraId): void
    {
        $this->exigirAdministrador($actor);
        DB::transaction(function () use ($actor, $operador, $infraestructuraId) {
            $operador = User::query()->lockForUpdate()->findOrFail($operador->id);
            if ($operador->rol !== Rol::Operador->value) {
                throw ValidationException::withMessages(['infraestructura_base_id' => 'Solo los operadores tienen infraestructura base.']);
            }
            if ($infraestructuraId !== null && ! InfraestructuraCritica::query()->whereKey($infraestructuraId)->exists()) {
                throw ValidationException::withMessages(['infraestructura_base_id' => 'Selecciona una infraestructura existente.']);
            }
            $anterior = $operador->infraestructura_base_id;
            if ($anterior === $infraestructuraId) {
                return;
            }
            $operador->forceFill(['infraestructura_base_id' => $infraestructuraId])->save();
            $this->auditoria->registrarOrganizacionInfraestructura('usuario.infraestructura_base_asignada', 'responsable_infraestructura',
                $operador->id, $actor, $operador, ['infraestructura_base_id'], ['infraestructura_base_id' => ['antes' => $anterior, 'despues' => $infraestructuraId]]);
        });
    }

    public function designarFinanciero(User $actor, User $supervisor, bool $designar): void
    {
        $this->exigirAdministrador($actor);
        DB::transaction(function () use ($actor, $supervisor, $designar) {
            $supervisor = User::query()->lockForUpdate()->findOrFail($supervisor->id);
            if ($designar) {
                if (! $supervisor->activo || $supervisor->rol !== Rol::Supervisor->value) {
                    throw ValidationException::withMessages(['user_id' => 'El Supervisor financiero debe ser un Supervisor activo.']);
                }
                $titular = InfraestructuraCritica::query()->where('supervisor_id', $supervisor->id)->pluck('codigo');
                if ($titular->isNotEmpty() || SustitucionSupervisor::query()->abiertas()->where('sustituto_id', $supervisor->id)->exists()) {
                    throw ValidationException::withMessages(['user_id' => 'Es responsable o sustituto de una infraestructura'
                        .($titular->isNotEmpty() ? ' ('.$titular->join(', ').')' : '').': primero designa a otro responsable.']);
                }
            }
            if ($supervisor->supervisor_financiero === $designar) {
                return;
            }
            $supervisor->forceFill(['supervisor_financiero' => $designar])->save();
            $this->auditoria->registrarOrganizacionInfraestructura($designar ? 'usuario.financiero_designado' : 'usuario.financiero_retirado', 'responsable_infraestructura',
                $supervisor->id, $actor, $supervisor, ['supervisor_financiero'], ['supervisor_financiero' => ['antes' => ! $designar, 'despues' => $designar]]);
        });
    }

    private function exigirAdministrador(User $actor): void
    {
        if (! $actor->activo || $actor->rol !== Rol::Administrador->value) {
            throw new AuthorizationException('Solo el Administrador gestiona la organización.');
        }
    }
}
