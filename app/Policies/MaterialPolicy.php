<?php

namespace App\Policies;

use App\Enums\Rol;
use App\Models\Material;
use App\Models\User;
use App\Support\Organizacion\AlcanceInfraestructura;
use App\Support\RevisionAsesor;

/**
 * Inventario de consumo (versión reducida): el inventario pertenece a una infraestructura crítica y lo custodia su
 * Supervisor en funciones (titular o sustituto). El Administrador consulta sin gestionar (B-30), salvo el ajuste
 * temporal de revisión del asesor (config/revision.php, «inventario»). El consumo y la devolución no se autorizan aquí:
 * los decide la política del mantenimiento donde se usa el material (RegistrarMovimientoMaterial).
 *
 * Costos: Auditor, Supervisor financiero y Supervisor de la infraestructura. El Administrador no recibe detalle
 * económico (B-23) y el Operador tampoco: ambos ven cantidades, nunca costos.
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

        return in_array($actor->rolDefinido(), [Rol::Administrador, Rol::Auditor], true)
            || ($material->infraestructura_id !== null && app(AlcanceInfraestructura::class)->puedeVer($actor, (int) $material->infraestructura_id));
    }

    /** El Supervisor en funciones de alguna infraestructura (o el ajuste del asesor). */
    public function create(User $actor): bool
    {
        return RevisionAsesor::administrador($actor, 'inventario')
            || ($actor->tienePermiso('recursos.gestionar') && $actor->rolDefinido() === Rol::Supervisor
                && app(AlcanceInfraestructura::class)->gestionadas($actor) !== []);
    }

    /** Editar datos, mínimos y punto de reorden; registrar entradas y ajustes; inactivar y reactivar. */
    public function gestiona(User $actor, Material $material): bool
    {
        return $material->infraestructura_id !== null && self::gestionaInfraestructura($actor, (int) $material->infraestructura_id);
    }

    /** Custodio del inventario de una infraestructura (almacenes, traslados y conteos): su Supervisor en funciones. */
    public static function gestionaInfraestructura(User $actor, ?int $infraestructuraId): bool
    {
        return RevisionAsesor::administrador($actor, 'inventario')
            || ($infraestructuraId !== null && $actor->tienePermiso('recursos.gestionar') && $actor->rolDefinido() === Rol::Supervisor
                && app(AlcanceInfraestructura::class)->gestiona($actor, $infraestructuraId));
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
            Rol::Supervisor => $actor->supervisor_financiero
                || ($material->infraestructura_id !== null && app(AlcanceInfraestructura::class)->gestiona($actor, (int) $material->infraestructura_id)),
            default => false,
        };
    }
}
