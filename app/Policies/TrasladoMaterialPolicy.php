<?php

namespace App\Policies;

use App\Enums\EstadoTraslado;
use App\Models\TrasladoMaterial;
use App\Models\User;

/**
 * Inventario: transferencias entre infraestructuras. Envía o autoriza quien custodia el material de origen; recibe el
 * Supervisor en funciones de la infraestructura de destino, distinto de quien envió; cancela (mientras está en
 * tránsito) quien custodia el origen.
 */
class TrasladoMaterialPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->tienePermiso('recursos.consultar');
    }

    public function view(User $actor, TrasladoMaterial $traslado): bool
    {
        return ($traslado->origen !== null && ($actor->can('view', $traslado->origen) || ($traslado->estado === EstadoTraslado::Solicitado
                && app(MaterialPolicy::class)->gestiona($actor, $traslado->origen))))
            || ($traslado->destino !== null && $actor->can('view', $traslado->destino))
            || $this->custodiaDestino($actor, $traslado);
    }

    public function recibir(User $actor, TrasladoMaterial $traslado): bool
    {
        return $traslado->estado === EstadoTraslado::EnTransito && (int) $traslado->enviado_por_id !== $actor->id
            && $this->custodiaDestino($actor, $traslado);
    }

    /** El Supervisor que custodia el material de origen autoriza o rechaza la transferencia pedida. */
    public function decidir(User $actor, TrasladoMaterial $traslado): bool
    {
        return $traslado->estado === EstadoTraslado::Solicitado && $traslado->origen !== null && (int) $traslado->solicitado_por_id !== $actor->id
            && app(MaterialPolicy::class)->gestiona($actor, $traslado->origen);
    }

    public function cancelar(User $actor, TrasladoMaterial $traslado): bool
    {
        return $traslado->estado === EstadoTraslado::EnTransito && $traslado->origen !== null
            && app(MaterialPolicy::class)->gestiona($actor, $traslado->origen);
    }

    private function custodiaDestino(User $actor, TrasladoMaterial $traslado): bool
    {
        return MaterialPolicy::gestionaInfraestructura($actor,
            $traslado->infraestructura_destino_id === null ? null : (int) $traslado->infraestructura_destino_id);
    }
}
