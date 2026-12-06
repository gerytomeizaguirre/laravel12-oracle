<?php

namespace App\Policies;

use App\Enums\EstadoConteo;
use App\Enums\Rol;
use App\Models\ConteoInventario;
use App\Models\User;
use App\Support\Organizacion\AlcanceInfraestructura;

/**
 * Inventario: conteo físico. Lo abre, cuenta, presenta y aprueba (ajustando la existencia), devuelve o anula el
 * Supervisor en funciones de la infraestructura: en la versión reducida cada infraestructura tiene un único
 * responsable. El Auditor y el Supervisor financiero consultan; el Operador no participa.
 */
class ConteoInventarioPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->tienePermiso('recursos.consultar') && $actor->rolDefinido() !== Rol::Operador;
    }

    public function view(User $actor, ConteoInventario $conteo): bool
    {
        return match ($actor->tienePermiso('recursos.consultar') ? $actor->rolDefinido() : null) {
            Rol::Administrador, Rol::Auditor => true,
            Rol::Supervisor => $conteo->infraestructura_id !== null
                && app(AlcanceInfraestructura::class)->puedeVer($actor, (int) $conteo->infraestructura_id),
            default => false,
        };
    }

    public function create(User $actor): bool
    {
        return app(MaterialPolicy::class)->create($actor);
    }

    public function contar(User $actor, ConteoInventario $conteo): bool
    {
        return $conteo->estado === EstadoConteo::Abierto && $this->custodia($actor, $conteo);
    }

    public function aprobar(User $actor, ConteoInventario $conteo): bool
    {
        return $conteo->estado === EstadoConteo::Presentado && $this->custodia($actor, $conteo);
    }

    public function anular(User $actor, ConteoInventario $conteo): bool
    {
        return $conteo->estado->vigente() && $this->custodia($actor, $conteo);
    }

    private function custodia(User $actor, ConteoInventario $conteo): bool
    {
        return MaterialPolicy::gestionaInfraestructura($actor, $conteo->infraestructura_id === null ? null : (int) $conteo->infraestructura_id);
    }
}
