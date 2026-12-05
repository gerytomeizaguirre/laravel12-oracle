<?php

namespace App\Policies;

use App\Enums\Rol;
use App\Models\Almacen;
use App\Models\User;

/** Inventario, etapa 2: almacenes. Los gestiona el Supervisor del área (D-31); el Administrador consulta (B-30). */
class AlmacenPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->tienePermiso('recursos.consultar');
    }

    public function view(User $actor, Almacen $almacen): bool
    {
        return match ($actor->tienePermiso('recursos.consultar') ? $actor->rolDefinido() : null) {
            Rol::Administrador, Rol::Auditor => true,
            Rol::Supervisor => $actor->supervisaArea((int) $almacen->area_id),
            Rol::Operador => (int) $almacen->area_id === (int) $actor->area_id,
            default => false,
        };
    }

    public function create(User $actor): bool
    {
        return app(MaterialPolicy::class)->create($actor);
    }

    public function update(User $actor, Almacen $almacen): bool
    {
        return MaterialPolicy::gestionaArea($actor, (int) $almacen->area_id);
    }
}
