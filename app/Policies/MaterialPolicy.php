<?php

namespace App\Policies;

use App\Enums\Rol;
use App\Models\Material;
use App\Models\User;
use App\Support\Organizacion\AlcanceInfraestructura;
use App\Support\RevisionAsesor;

/**
 * Inventario de consumo (etapa 1). D-31 (adoptada por recomendación, pendiente de ratificar): custodia el material el
 * Supervisor del área, con acceso al proceso si lo tiene; es la misma regla que M9 (RecursoPolicy::gestiona). El
 * Administrador consulta sin gestionar (B-30), salvo el ajuste temporal de revisión del asesor
 * (config/revision.php, «inventario»). El consumo y la devolución no se autorizan aquí: los decide la política de la
 * actividad o del mantenimiento donde se usa el material (RegistrarMovimientoMaterial).
 *
 * Costos: Auditor (procesos asignados) y Supervisor del área. El Administrador no recibe detalle económico (B-23) y
 * el Operador tampoco: ambos ven cantidades, nunca costos.
 */
class MaterialPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->tienePermiso('recursos.consultar');
    }

    /** Mismo criterio que Material::scopeVisiblePara: conocer el ID no da acceso. */
    public function view(User $actor, Material $material): bool
    {
        if (! $actor->tienePermiso('recursos.consultar')) {
            return false;
        }
        // Versión reducida: inventario de una infraestructura visible (incluye Auditor y Supervisor financiero).
        if (in_array($actor->rolDefinido(), [Rol::Administrador, Rol::Auditor], true)
            || ($material->infraestructura_id !== null && app(AlcanceInfraestructura::class)->puedeVer($actor, (int) $material->infraestructura_id))) {
            return true;
        }

        // Transición: regla anterior por área y proceso.
        return match ($actor->rolDefinido()) {
            Rol::Supervisor => $actor->supervisaArea((int) $material->area_id) && $material->procesoAlAlcance($actor),
            Rol::Operador => $material->proceso_id !== null ? $actor->tieneProcesoAsignado((int) $material->proceso_id)
                : (int) $material->area_id === (int) $actor->area_id,
            default => false,
        };
    }

    public function create(User $actor): bool
    {
        // Versión reducida: el Supervisor en funciones de alguna infraestructura. Transición: también el de un área.
        return RevisionAsesor::administrador($actor, 'inventario')
            || ($actor->tienePermiso('recursos.gestionar') && $actor->rolDefinido() === Rol::Supervisor
                && (app(AlcanceInfraestructura::class)->gestionadas($actor) !== [] || $actor->areasSupervisadas()->where('areas.activo', true)->exists()));
    }

    /** Editar datos, mínimos y punto de reorden; registrar entradas y ajustes; inactivar y reactivar. */
    public function gestiona(User $actor, Material $material): bool
    {
        return RevisionAsesor::administrador($actor, 'inventario')
            || ($actor->tienePermiso('recursos.gestionar') && $actor->rolDefinido() === Rol::Supervisor
                && (($material->infraestructura_id !== null && app(AlcanceInfraestructura::class)->gestiona($actor, (int) $material->infraestructura_id))
                    // Transición: regla anterior por área y proceso.
                    || ($actor->supervisaArea((int) $material->area_id) && $material->procesoAlAlcance($actor))));
    }

    /** Custodio de un área (almacenes, traslados y conteos): Supervisor con gestión de recursos, o el ajuste del asesor. */
    public static function gestionaArea(User $actor, int $areaId): bool
    {
        return RevisionAsesor::administrador($actor, 'inventario')
            || ($actor->tienePermiso('recursos.gestionar') && $actor->rolDefinido() === Rol::Supervisor && $actor->supervisaArea($areaId));
    }

    public function update(User $actor, Material $material): bool
    {
        return $material->activo && $this->gestiona($actor, $material);
    }

    public function registrarMovimiento(User $actor, Material $material): bool
    {
        return $material->activo && $this->gestiona($actor, $material);
    }

    public function cambiarEstado(User $actor, Material $material): bool
    {
        return $this->gestiona($actor, $material);
    }

    public function verCostos(User $actor, Material $material): bool
    {
        return $this->view($actor, $material) && $actor->puedeAcceder() && match ($actor->rolDefinido()) {
            Rol::Auditor => true,
            // Versión reducida: el financiero y el Supervisor en funciones de su infraestructura; en transición, el del área.
            Rol::Supervisor => $actor->supervisor_financiero || $actor->supervisaArea((int) $material->area_id)
                || ($material->infraestructura_id !== null && app(AlcanceInfraestructura::class)->gestiona($actor, (int) $material->infraestructura_id)),
            default => false,
        };
    }
}
