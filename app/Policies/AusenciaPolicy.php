<?php

namespace App\Policies;

use App\Models\Ausencia;
use App\Models\User;
use App\Queries\Campo\PersonalCampo;

/**
 * Equipos de campo, etapa 2. Registra y anula ausencias un Supervisor de alguna área de la persona, nunca la propia
 * (la de un supervisor la registra otro). El tipo solo lo ven la persona y sus supervisores; el Administrador y el
 * Auditor ven solo el período.
 */
class AusenciaPolicy
{
    public function registrarPara(User $actor, User $persona): bool
    {
        return $actor->id !== $persona->id && $persona->puedeAcceder() && PersonalCampo::supervisaA($actor, $persona);
    }

    public function anular(User $actor, Ausencia $ausencia): bool
    {
        return $ausencia->anulada_at === null && $ausencia->usuario !== null && $this->registrarPara($actor, $ausencia->usuario);
    }

    public function verDetalle(User $actor, Ausencia $ausencia): bool
    {
        return (int) $ausencia->user_id === $actor->id || ($ausencia->usuario !== null && PersonalCampo::supervisaA($actor, $ausencia->usuario));
    }
}
