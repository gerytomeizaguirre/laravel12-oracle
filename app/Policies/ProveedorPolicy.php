<?php

namespace App\Policies;

use App\Enums\FacultadContractual;
use App\Enums\Rol;
use App\Models\Proveedor;
use App\Models\User;
use App\Queries\Proyectos\FacultadesContractuales;
use App\Support\RevisionAsesor;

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
        if (RevisionAsesor::administrador($actor, 'contratacion')) {
            return true;
        }
        if ($actor->rolDefinido() === Rol::Auditor) {
            return $proveedor->contratos()->whereHas('proyecto', fn ($q) => $q->visiblePara($actor))->exists();
        }

        // B-23: sin acceso del Administrador a la ficha (contacto, contratos, homologaciones y evidencias), ni global ni
        // a través de proyectos visibles. Su única actuación es asignar el alcance de un histórico (B-31, regularizarAlcance).
        if ($actor->rolDefinido() !== Rol::Supervisor) {
            return false;
        }

        return ($proveedor->area_id !== null && $proveedor->proceso_id !== null
                && $actor->supervisaArea((int) $proveedor->area_id)
                && $actor->tieneProcesoAsignado((int) $proveedor->proceso_id))
            || $proveedor->contratos()->whereHas('proyecto', fn ($q) => $q->visiblePara($actor))->exists();
    }

    /**
     * B-31 (opción B): el Administrador asigna únicamente el área y el proceso de un histórico sin alcance completo. No
     * ve la ficha, no fija el tipo ni homologa; un proveedor ya regularizado no admite este acto.
     */
    public function regularizarAlcance(User $actor, Proveedor $proveedor): bool
    {
        return $actor->tienePermiso('proveedores.regularizar') && $proveedor->pendienteDeAlcance();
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

        return $proveedor->area_id !== null && $proveedor->proceso_id !== null
            && $actor->tieneProcesoAsignado((int) $proveedor->proceso_id)
            && ($actor->rolDefinido() === Rol::Auditor
                || $actor->supervisaArea((int) $proveedor->area_id));
    }
}
