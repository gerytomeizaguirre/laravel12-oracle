<?php

namespace App\Policies;

use App\Enums\EstadoContrato;
use App\Enums\Rol;
use App\Models\Contrato;
use App\Models\GarantiaContrato;
use App\Models\User;

class GarantiaContratoPolicy
{
    public function view(User $actor, GarantiaContrato $garantia): bool
    {
        return $actor->can('view', $garantia->contrato);
    }

    public function create(User $actor, Contrato $contrato): bool
    {
        if (! $actor->tienePermiso('contratos.gestionar') || ! $actor->can('view', $contrato)
            || ! in_array($contrato->estado, [EstadoContrato::Formalizado, EstadoContrato::Terminado], true)) {
            return false;
        }
        $orden = $contrato->proyecto->operacion;

        return match ($actor->rolDefinido()) {
            Rol::Administrador => true,
            Rol::Supervisor => $actor->supervisaArea((int) $orden->area_id) && $orden->procesoAlAlcance($actor),
            default => false,
        };
    }

    public function update(User $actor, GarantiaContrato $garantia): bool
    {
        return $this->create($actor, $garantia->contrato);
    }

    public function documentar(User $actor, GarantiaContrato $garantia): bool
    {
        return $this->update($actor, $garantia);
    }

    public function descargar(User $actor, GarantiaContrato $garantia): bool
    {
        return $this->view($actor, $garantia);
    }
}
