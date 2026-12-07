<?php

namespace App\Policies;

use App\Enums\Rol;
use App\Models\PresupuestoAnual;
use App\Models\User;
use App\Support\Organizacion\AlcanceInfraestructura;

/**
 * Presupuesto anual institucional (ajuste del asesor): lo crea y lo reparte entre infraestructuras el Administrador.
 * Cada Supervisor consulta y maneja el de sus infraestructuras (compromisos, gastos y pagos de sus compras).
 */
class PresupuestoAnualPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->puedeAcceder() && in_array($actor->rolDefinido(), [Rol::Administrador, Rol::Supervisor], true);
    }

    public function view(User $actor, PresupuestoAnual $presupuesto): bool
    {
        return $this->viewAny($actor);
    }

    public function create(User $actor): bool
    {
        return $actor->puedeAcceder() && $actor->rolDefinido() === Rol::Administrador;
    }

    /** Infraestructuras cuyo estado de cuenta puede ver el actor (null = todas). @return list<int>|null */
    public static function infraestructurasVisibles(User $actor): ?array
    {
        if ($actor->rolDefinido() === Rol::Supervisor) {
            return app(AlcanceInfraestructura::class)->visibles($actor) ?? [];
        }

        return null;
    }
}
