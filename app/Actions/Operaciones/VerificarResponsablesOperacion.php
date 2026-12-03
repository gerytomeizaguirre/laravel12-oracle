<?php

namespace App\Actions\Operaciones;

use App\Enums\Rol;
use App\Models\Area;
use App\Models\User;
use App\Support\RevisionAsesor;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Revalida dentro de la transacción las relaciones organizacionales de una operación:
 * área activa, que el actor la gestione y que el supervisor sea una cuenta activa con rol
 * Supervisor asignada a esa área. Bloquea las filas para impedir cambios concurrentes.
 */
class VerificarResponsablesOperacion
{
    public function verificar(User $actor, int $areaId, int $supervisorId): void
    {
        $this->areaActiva($areaId);

        // B-30: sin excepción por rol. Solo un Supervisor activo que siga a cargo del área (filas bloqueadas) gestiona sus órdenes.
        if (! RevisionAsesor::administrador($actor, 'proyectos')
            && (! $actor->activo || $actor->rolDefinido() !== Rol::Supervisor || ! $this->supervisa($actor->id, $areaId))) {
            throw ValidationException::withMessages(['area_id' => 'Solo puedes gestionar operaciones de tus áreas a cargo.']);
        }

        $this->supervisorDelArea($areaId, $supervisorId);
    }

    /** Área existente y activa (bloqueada). M6.2 la usa sin actor para las órdenes generadas por el programador. */
    public function areaActiva(int $areaId): void
    {
        $area = Area::query()->whereKey($areaId)->lockForUpdate()->first();
        if ($area === null || ! $area->activo) {
            throw ValidationException::withMessages(['area_id' => 'Selecciona un área activa.']);
        }
    }

    /** Supervisor: cuenta activa con rol Supervisor asignada al área (filas bloqueadas). */
    public function supervisorDelArea(int $areaId, int $supervisorId): void
    {
        $supervisorValido = User::query()->whereKey($supervisorId)
            ->where('rol', Rol::Supervisor->value)->where('activo', true)
            ->lockForUpdate()->exists();
        if (! $supervisorValido || ! $this->supervisa($supervisorId, $areaId)) {
            throw ValidationException::withMessages([
                'supervisor_id' => 'El supervisor debe ser una cuenta activa con rol de supervisor asignada al área seleccionada.',
            ]);
        }
    }

    /**
     * M5.2: en una orden con proceso, el supervisor a cargo debe tener asignación vigente a ese proceso;
     * si no, no podría consultar la orden que supervisa. No se asigna a nadie automáticamente.
     */
    public function supervisorDelProceso(int $supervisorId, ?int $procesoId): void
    {
        if ($procesoId === null) {
            return;
        }
        $asignado = DB::table('proceso_usuario')->where('proceso_id', $procesoId)->where('user_id', $supervisorId)
            ->where('activo', true)->lockForUpdate()->exists();
        if (! $asignado) {
            throw ValidationException::withMessages([
                'supervisor_id' => 'El supervisor a cargo debe tener acceso asignado al proceso de la orden.',
            ]);
        }
    }

    private function supervisa(int $usuarioId, int $areaId): bool
    {
        return DB::table('area_supervisor')->where('area_id', $areaId)->where('user_id', $usuarioId)->lockForUpdate()->exists();
    }
}
