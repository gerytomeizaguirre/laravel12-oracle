<?php

namespace App\Policies;

use App\Enums\FacultadContractual;
use App\Enums\Rol;
use App\Models\Proveedor;
use App\Models\User;
use App\Queries\Proyectos\FacultadesContractuales;

class ProveedorPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->tienePermiso('proveedores.consultar');
    }

    public function view(User $actor, Proveedor $proveedor): bool
    {
        if (! $this->viewAny($actor)) {
            return false;
        }
        if ($actor->rolDefinido() === Rol::Auditor) {
            return $proveedor->contratos()->whereHas('proyecto', fn ($q) => $q->visiblePara($actor))->exists();
        }

        return $actor->rolDefinido() === Rol::Administrador
            || ($proveedor->area_id !== null && $proveedor->proceso_id !== null
                && $actor->supervisaArea((int) $proveedor->area_id)
                && $actor->tieneProcesoAsignado((int) $proveedor->proceso_id))
            || $proveedor->contratos()->whereHas('proyecto', fn ($q) => $q->visiblePara($actor))->exists();
    }

    public function create(User $actor): bool
    {
        return app(FacultadesContractuales::class)->tieneAlguna($actor, FacultadContractual::Gestor);
    }

    public function update(User $actor, Proveedor $proveedor): bool
    {
        return $proveedor->area_id !== null && $proveedor->proceso_id !== null
            && app(FacultadesContractuales::class)->tiene($actor, (int) $proveedor->area_id,
                (int) $proveedor->proceso_id, FacultadContractual::Gestor);
    }

    public function solicitarHomologacion(User $actor, Proveedor $proveedor): bool
    {
        return $proveedor->activo && $this->update($actor, $proveedor);
    }

    public function decidirHomologacion(User $actor, Proveedor $proveedor): bool
    {
        return $proveedor->activo && app(FacultadesContractuales::class)->tieneAlguna($actor, FacultadContractual::Responsable);
    }

    public function descargarDocumento(User $actor, Proveedor $proveedor): bool
    {
        if (! $this->view($actor, $proveedor)) {
            return false;
        }
        if ($actor->rolDefinido() === Rol::Administrador) {
            return true;
        }

        return $proveedor->area_id !== null && $proveedor->proceso_id !== null
            && $actor->tieneProcesoAsignado((int) $proveedor->proceso_id)
            && ($actor->rolDefinido() === Rol::Auditor
                || $actor->supervisaArea((int) $proveedor->area_id));
    }
}
