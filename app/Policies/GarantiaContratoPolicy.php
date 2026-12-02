<?php

namespace App\Policies;

use App\Enums\EstadoContrato;
use App\Enums\FacultadContractual;
use App\Models\Contrato;
use App\Models\GarantiaContrato;
use App\Models\User;
use App\Queries\Proyectos\FacultadesContractuales;

class GarantiaContratoPolicy
{
    /** B-23: la garantía y sus documentos (contractual_economica) siguen el detalle contractual, no la ficha administrativa. */
    public function view(User $actor, GarantiaContrato $garantia): bool
    {
        return $actor->can('verDetalle', $garantia->contrato);
    }

    public function create(User $actor, Contrato $contrato): bool
    {
        if (! $actor->can('view', $contrato)
            || ! in_array($contrato->estado, [EstadoContrato::Borrador, EstadoContrato::Formalizado, EstadoContrato::Terminado], true)) {
            return false;
        }
        $orden = $contrato->proyecto->operacion;

        return $orden->proceso_id !== null && app(FacultadesContractuales::class)->tiene($actor,
            (int) $orden->area_id, (int) $orden->proceso_id, FacultadContractual::Gestor);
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
