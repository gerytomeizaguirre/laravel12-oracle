<?php

namespace App\Policies;

use App\Enums\Rol;
use App\Models\PresupuestoAnual;
use App\Models\User;
use App\Support\Organizacion\AlcanceInfraestructura;

/**
 * Presupuesto anual institucional (versión reducida): lo crea el Supervisor financiero, que también lo distribuye
 * entre infraestructuras en Finanzas. Lo consultan el Auditor y el Supervisor financiero (todas las infraestructuras) y
 * el Supervisor (las suyas). El Administrador no ve importes. Los compromisos, gastos e ingresos los registra el
 * Supervisor que gestiona el mantenimiento o la compra de origen.
 */
class PresupuestoAnualPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->puedeAcceder() && in_array($actor->rolDefinido(), [Rol::Auditor, Rol::Supervisor], true);
    }

    public function view(User $actor, PresupuestoAnual $presupuesto): bool
    {
        return $this->viewAny($actor);
    }

    public function create(User $actor): bool
    {
        return $actor->puedeAcceder() && $actor->rolDefinido() === Rol::Supervisor && (bool) $actor->supervisor_financiero;
    }

    /** Infraestructuras cuyo estado de cuenta puede ver el actor (null = todas). @return list<int>|null */
    public static function infraestructurasVisibles(User $actor): ?array
    {
        if ($actor->rolDefinido() === Rol::Supervisor && ! $actor->supervisor_financiero) {
            return app(AlcanceInfraestructura::class)->visibles($actor) ?? [];
        }

        return null;
    }
}
