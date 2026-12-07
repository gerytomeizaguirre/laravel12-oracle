<?php

namespace App\Queries\Activos;

use App\Enums\EstadoInfraestructura;
use App\Models\Activo;
use App\Models\InfraestructuraCritica;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Opciones para reportar una falla desde una infraestructura crítica.
 * Solo se ofrecen activos habilitados y visibles de esta infraestructura.
 */
class ContextoFallaInfraestructura
{
    public function activos(User $actor, InfraestructuraCritica $infraestructura): Collection
    {
        if ($infraestructura->estado === EstadoInfraestructura::DadaDeBaja) {
            return collect();
        }

        return Activo::query()->where('activos.infraestructura_id', $infraestructura->id)->where('activos.activo', true)
            ->visiblePara($actor)->orderBy('codigo')->get(['id', 'codigo', 'nombre', 'infraestructura_id']);
    }
}
