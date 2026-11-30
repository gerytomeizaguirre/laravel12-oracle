<?php

namespace App\Policies;

use App\Models\Activo;
use App\Models\CodigoQr;
use App\Models\Recurso;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * Fase 5 (D-09). El QR identifica; abrir la ficha lo decide su propia Policy (view), nunca este código.
 *
 * Gestionar (generar, regenerar, invalidar y descargar la etiqueta) queda, de forma provisional y hasta ratificar la
 * «política de invalidación y regeneración» (D-09 §8), en quien ya administra la ficha: ActivoPolicy::update
 * (activos.administrar) y RecursoPolicy::update. No se crea un permiso ni un acceso paralelo.
 */
class CodigoQrPolicy
{
    public function gestionar(User $actor, Activo|Recurso $ficha): bool
    {
        return Gate::forUser($actor)->allows('view', $ficha) && Gate::forUser($actor)->allows('update', $ficha);
    }

    /** Resolver un QR exige poder ver la ficha que identifica. Un QR invalidado no resuelve para nadie. */
    public function resolver(User $actor, CodigoQr $codigo): bool
    {
        return $codigo->vigente() && Gate::forUser($actor)->allows('view', $codigo->ficha());
    }
}
