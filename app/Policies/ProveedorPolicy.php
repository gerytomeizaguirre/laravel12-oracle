<?php

namespace App\Policies;

use App\Enums\Rol;
use App\Models\Proveedor;
use App\Models\User;

class ProveedorPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->tienePermiso('proveedores.consultar');
    }

    public function view(User $actor, Proveedor $proveedor): bool
    {
        return $this->viewAny($actor)
            && ($actor->rolDefinido() !== Rol::Auditor || $proveedor->contratos()
                ->whereHas('proyecto', fn ($q) => $q->visiblePara($actor))->exists());
    }

    public function create(User $actor): bool
    {
        return $actor->tienePermiso('proveedores.gestionar') && $actor->rolDefinido() === Rol::Administrador;
    }

    public function update(User $actor, Proveedor $proveedor): bool
    {
        return $this->create($actor);
    }
}
