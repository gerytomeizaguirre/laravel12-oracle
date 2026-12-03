<?php

namespace App\Policies;

use App\Enums\Rol;
use App\Models\PresupuestoAnual;
use App\Models\User;

/**
 * Presupuesto anual institucional: lo crea y distribuye entre áreas el Administrador (configuración presupuestaria);
 * lo consultan Administrador y Auditor (todas las áreas) y el Supervisor (sus áreas). Los compromisos, gastos e
 * ingresos los registra el Supervisor que gestiona el mantenimiento o el proyecto de origen.
 */
class PresupuestoAnualPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->puedeAcceder() && in_array($actor->rolDefinido(), [Rol::Administrador, Rol::Auditor, Rol::Supervisor], true);
    }

    public function view(User $actor, PresupuestoAnual $presupuesto): bool
    {
        return $this->viewAny($actor);
    }

    public function create(User $actor): bool
    {
        return $actor->tienePermiso('presupuestos.administrar');
    }

    /** Los presupuestos de años pasados son históricos: no se redistribuyen ni se reasignan. */
    public function update(User $actor, PresupuestoAnual $presupuesto): bool
    {
        return $actor->tienePermiso('presupuestos.administrar') && ! $presupuesto->esHistorico();
    }

    /** Áreas cuyo balance puede ver el actor (null = todas). @return list<int>|null */
    public static function areasVisibles(User $actor): ?array
    {
        return $actor->rolDefinido() === Rol::Supervisor ? array_map('intval', $actor->idsAreasSupervisadas()) : null;
    }
}
