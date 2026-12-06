<?php

namespace App\Policies;

use App\Enums\Rol;
use App\Models\Activo;
use App\Models\AlertaCondicion;
use App\Models\User;
use App\Support\Organizacion\AlcanceInfraestructura;
use App\Queries\Medicion\FacultadesMedicion;

/** Fase 4 (D-08 §3.3): alertas de condición. Consulta según el activo; decide el Supervisor del activo. */
class AlertaCondicionPolicy
{
    public function __construct(private FacultadesMedicion $facultades) {}

    public function viewAny(User $actor): bool
    {
        return $actor->tienePermiso('activos.consultar');
    }

    public function view(User $actor, AlertaCondicion $alerta): bool
    {
        return Activo::query()->visiblePara($actor)->whereKey($alerta->activo_id)->exists();
    }

    public function decidir(User $actor, AlertaCondicion $alerta): bool
    {
        return $alerta->estado->abierta() && $this->facultades->supervisorDelActivo($actor, $this->activo($alerta));
    }

    /** Seguimiento: Supervisor del activo u Operador que trabaja en su infraestructura. */
    public function anotar(User $actor, AlertaCondicion $alerta): bool
    {
        $activo = $this->activo($alerta);

        return $this->facultades->supervisorDelActivo($actor, $activo)
            || ($actor->activo && $actor->rolDefinido() === Rol::Operador && $activo?->infraestructura_id !== null
                && in_array((int) $activo->infraestructura_id, app(AlcanceInfraestructura::class)->deTrabajo($actor), true));
    }

    private function activo(AlertaCondicion $alerta): ?Activo
    {
        return Activo::query()->find($alerta->activo_id);
    }
}
