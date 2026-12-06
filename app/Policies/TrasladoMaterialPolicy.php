<?php

namespace App\Policies;

use App\Enums\EstadoTraslado;
use App\Models\TrasladoMaterial;
use App\Models\User;

/**
 * Inventario, etapa 2: traslados. Envía quien custodia el material de origen (registrarMovimiento); recibe un custodio
 * del área de destino distinto de quien envió; cancela (mientras está en tránsito) quien custodia el origen.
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
            || MaterialPolicy::gestionaArea($actor, (int) $traslado->area_destino_id);
    }

    public function recibir(User $actor, TrasladoMaterial $traslado): bool
    {
        return $traslado->estado === EstadoTraslado::EnTransito && (int) $traslado->enviado_por_id !== $actor->id
            && MaterialPolicy::gestionaArea($actor, (int) $traslado->area_destino_id);
    }

    /** Versión reducida: el Supervisor que custodia el material de origen autoriza o rechaza la transferencia pedida. */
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
}
