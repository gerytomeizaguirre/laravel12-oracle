<?php

namespace App\Policies;

use App\Enums\Rol;
use App\Models\RegistroTiempo;
use App\Models\User;
use App\Support\Organizacion\AlcanceInfraestructura;

/**
 * Equipos de campo, etapa 1. Pausa su tramo quien lo abrió. Anula un tramo cerrado un Supervisor del área del trabajo
 * distinto de quien lo registró (separación de funciones), con motivo.
 */
class RegistroTiempoPolicy
{
    public function view(User $actor, RegistroTiempo $registro): bool
    {
        return RegistroTiempo::query()->whereKey($registro->id)->visiblePara($actor)->exists();
    }

    public function pausar(User $actor, RegistroTiempo $registro): bool
    {
        return $actor->puedeAcceder() && (int) $registro->user_id === $actor->id && $registro->enCurso();
    }

    public function anular(User $actor, RegistroTiempo $registro): bool
    {
        $infraestructura = $registro->infraestructuraId();

        return $actor->puedeAcceder() && $actor->rolDefinido() === Rol::Supervisor && $registro->fin !== null && $registro->anulado_at === null
            && (int) $registro->user_id !== $actor->id && $infraestructura !== null && app(AlcanceInfraestructura::class)->gestiona($actor, $infraestructura);
    }
}
