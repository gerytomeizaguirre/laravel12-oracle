<?php

namespace App\Actions\Activos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoInfraestructura;
use App\Enums\EstadoMantenimiento;
use App\Models\Area;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Fase 2: baja administrativa y reactivación de una infraestructura crítica. No se borra: conserva sus activos
 * históricos, mantenimientos y reportes. La baja exige que no queden activos habilitados ni mantenimientos abiertos.
 */
class GestionInfraestructuras
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    public function darDeBaja(User $actor, InfraestructuraCritica $infraestructura, string $motivo): InfraestructuraCritica
    {
        return DB::transaction(function () use ($actor, $infraestructura, $motivo) {
            $actual = InfraestructuraCritica::query()->lockForUpdate()->findOrFail($infraestructura->id);
            Gate::forUser($actor)->authorize('darDeBaja', $actual);
            $habilitados = $actual->activos()->where('activo', true)->count();
            if ($habilitados > 0) {
                throw ValidationException::withMessages(['motivo' => "No puedes dar de baja la infraestructura porque todavía tiene {$habilitados} activo(s) habilitado(s). Desactívalos o trasládalos primero."]);
            }
            $abiertos = Mantenimiento::query()->whereIn('activo_id', $actual->activos()->select('id'))
                ->whereNotIn('estado', [EstadoMantenimiento::Finalizado->value, EstadoMantenimiento::Cancelado->value])->count();
            if ($abiertos > 0) {
                throw ValidationException::withMessages(['motivo' => "No puedes dar de baja la infraestructura porque tiene {$abiertos} mantenimiento(s) sin finalizar."]);
            }
            $antes = $actual->estado;
            $actual->forceFill(['estado' => EstadoInfraestructura::DadaDeBaja])->save();
            $this->auditoria->registrarInfraestructura('infraestructura.dada_de_baja', $actual, $actor, ['estado', 'motivo'],
                ['estado' => ['antes' => $antes->value, 'despues' => EstadoInfraestructura::DadaDeBaja->value], 'motivo' => $motivo]);

            return $actual;
        });
    }

    public function reactivar(User $actor, InfraestructuraCritica $infraestructura, string $motivo): InfraestructuraCritica
    {
        return DB::transaction(function () use ($actor, $infraestructura, $motivo) {
            $actual = InfraestructuraCritica::query()->lockForUpdate()->findOrFail($infraestructura->id);
            Gate::forUser($actor)->authorize('reactivar', $actual);
            if (! Area::query()->whereKey($actual->area_id)->where('activo', true)->exists()) {
                throw ValidationException::withMessages(['motivo' => 'Activa primero el área de la infraestructura.']);
            }
            $actual->forceFill(['estado' => EstadoInfraestructura::Operativa])->save();
            $this->auditoria->registrarInfraestructura('infraestructura.reactivada', $actual, $actor, ['estado', 'motivo'],
                ['estado' => ['antes' => EstadoInfraestructura::DadaDeBaja->value, 'despues' => EstadoInfraestructura::Operativa->value], 'motivo' => $motivo]);

            return $actual;
        });
    }
}
