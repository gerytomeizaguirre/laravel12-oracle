<?php

namespace App\Policies;

use App\Enums\EstadoConteo;
use App\Enums\Rol;
use App\Models\ConteoInventario;
use App\Models\Proceso;
use App\Models\User;

/**
 * Inventario, etapa 2: conteo físico. Abren, cuentan y presentan los custodios del área; aprueba (y ajusta la
 * existencia) o devuelve otro custodio distinto de quien presentó. El Auditor consulta; el Operador no participa.
 */
class ConteoInventarioPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->tienePermiso('recursos.consultar') && $actor->rolDefinido() !== Rol::Operador;
    }

    public function view(User $actor, ConteoInventario $conteo): bool
    {
        return match ($actor->tienePermiso('recursos.consultar') ? $actor->rolDefinido() : null) {
            Rol::Administrador => true,
            Rol::Supervisor => $actor->supervisaArea((int) $conteo->area_id),
            Rol::Auditor => Proceso::query()->where('area_id', $conteo->area_id)->whereIn('id', $actor->consultaProcesosAsignados())->exists(),
            default => false,
        };
    }

    public function create(User $actor): bool
    {
        return app(MaterialPolicy::class)->create($actor);
    }

    public function contar(User $actor, ConteoInventario $conteo): bool
    {
        return $conteo->estado === EstadoConteo::Abierto && MaterialPolicy::gestionaArea($actor, (int) $conteo->area_id);
    }

    public function aprobar(User $actor, ConteoInventario $conteo): bool
    {
        return $conteo->estado === EstadoConteo::Presentado && (int) $conteo->presentado_por_id !== $actor->id
            && MaterialPolicy::gestionaArea($actor, (int) $conteo->area_id);
    }

    public function anular(User $actor, ConteoInventario $conteo): bool
    {
        return $conteo->estado->vigente() && MaterialPolicy::gestionaArea($actor, (int) $conteo->area_id);
    }
}
