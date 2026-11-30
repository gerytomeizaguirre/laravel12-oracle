<?php

namespace App\Policies;

use App\Enums\Rol;
use App\Models\Activo;
use App\Models\AlertaCondicion;
use App\Models\Proceso;
use App\Models\User;
use App\Queries\Medicion\FacultadesMedicion;

/** Fase 4 (D-08 §3.3): alertas de condición. Consulta según el activo; decide el Supervisor del proceso. */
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
        return $alerta->estado->abierta() && $this->facultades->supervisorDelProceso($actor, $this->proceso($alerta));
    }

    /** Seguimiento: Supervisor del proceso u Operador con acceso al proceso del activo. */
    public function anotar(User $actor, AlertaCondicion $alerta): bool
    {
        $proceso = $this->proceso($alerta);

        return $this->facultades->supervisorDelProceso($actor, $proceso)
            || ($actor->activo && $actor->rolDefinido() === Rol::Operador && $proceso && $actor->tieneProcesoAsignado((int) $proceso->id));
    }

    private function proceso(AlertaCondicion $alerta): ?Proceso
    {
        return Proceso::query()->find(Activo::query()->whereKey($alerta->activo_id)->value('proceso_id'));
    }
}
