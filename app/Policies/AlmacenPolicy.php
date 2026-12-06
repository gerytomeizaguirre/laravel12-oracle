<?php

namespace App\Policies;

use App\Enums\Rol;
use App\Models\Almacen;
use App\Models\User;
use App\Support\Organizacion\AlcanceInfraestructura;

/** Inventario: almacenes. Los gestiona el Supervisor en funciones de su infraestructura; el Administrador consulta (B-30). */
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
            Rol::Supervisor, Rol::Operador => $almacen->infraestructura_id !== null
                && app(AlcanceInfraestructura::class)->puedeVer($actor, (int) $almacen->infraestructura_id),
            default => false,
        };
    }

    public function create(User $actor): bool
    {
        return app(MaterialPolicy::class)->create($actor);
    }

    public function update(User $actor, Almacen $almacen): bool
    {
        return MaterialPolicy::gestionaInfraestructura($actor, $almacen->infraestructura_id === null ? null : (int) $almacen->infraestructura_id);
    }
}
