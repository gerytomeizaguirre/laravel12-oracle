<?php

namespace App\Policies;

use App\Enums\Rol;
use App\Models\Proveedor;
use App\Models\User;
use App\Support\Organizacion\AlcanceInfraestructura;
use App\Support\RevisionAsesor;

/**
 * Proveedores y contratistas: registro simple y común a toda la institución, sin homologación ni alcance por área o
 * proceso. Los consultan los Supervisores y el Auditor; los registran y mantienen los Supervisores en funciones de
 * alguna infraestructura. El Administrador no consulta la ficha (B-23), salvo el ajuste temporal del asesor.
 */
class ProveedorPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->tienePermiso('proveedores.consultar')
            && ($actor->rolDefinido() !== Rol::Administrador || RevisionAsesor::administrador($actor, 'contratacion'));
    }

    public function view(User $actor, Proveedor $proveedor): bool
    {
        return $this->viewAny($actor);
    }

    public function create(User $actor): bool
    {
        return RevisionAsesor::administrador($actor, 'contratacion')
            || ($actor->tienePermiso('proveedores.gestionar') && $actor->puedeAcceder() && $actor->rolDefinido() === Rol::Supervisor
                && ! $actor->supervisor_financiero && app(AlcanceInfraestructura::class)->gestionadas($actor) !== []);
    }

    public function update(User $actor, Proveedor $proveedor): bool
    {
        return $this->create($actor);
    }

    public function descargarDocumento(User $actor, Proveedor $proveedor): bool
    {
        return $this->view($actor, $proveedor);
    }
}
