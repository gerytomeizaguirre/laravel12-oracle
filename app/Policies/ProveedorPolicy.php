<?php

namespace App\Policies;

use App\Enums\Rol;
use App\Models\Proveedor;
use App\Models\User;
use App\Support\Organizacion\AlcanceInfraestructura;

/**
 * Proveedores y contratistas: registro simple y común a toda la institución, sin homologación ni alcance por área o
 * proceso. Los consultan los Supervisores y el Auditor; los registran y mantienen los Supervisores en funciones de
 * alguna infraestructura. El Administrador no consulta la ficha (B-23), salvo el ajuste temporal del asesor.
 */
class ProveedorPolicy
{
    public function viewAny(User $actor): bool
    {
        // Ajuste del asesor (tres roles): el Administrador y los Supervisores consultan; el Operador no.
        return $actor->puedeAcceder() && in_array($actor->rolDefinido(), [Rol::Administrador, Rol::Supervisor], true);
    }

    public function view(User $actor, Proveedor $proveedor): bool
    {
        return $this->viewAny($actor);
    }

    public function create(User $actor): bool
    {
        // Registran el Administrador (contratistas de proyectos de infraestructura nueva) y los Supervisores con infraestructura.
        return $actor->puedeAcceder() && ($actor->rolDefinido() === Rol::Administrador
            || ($actor->rolDefinido() === Rol::Supervisor && app(AlcanceInfraestructura::class)->gestionadas($actor) !== []));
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
