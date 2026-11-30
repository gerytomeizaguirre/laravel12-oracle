<?php

namespace App\Policies;

use App\Enums\EstadoContrato;
use App\Enums\FacultadContractual;
use App\Enums\ModalidadProyecto;
use App\Models\Contrato;
use App\Models\Proyecto;
use App\Models\User;
use App\Queries\Proyectos\FacultadesContractuales;

class ContratoPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->tienePermiso('contratos.consultar');
    }

    public function view(User $actor, Contrato $contrato): bool
    {
        return $this->viewAny($actor) && $actor->can('view', $contrato->proyecto);
    }

    public function create(User $actor, Proyecto $proyecto): bool
    {
        $orden = $proyecto->operacion;

        return $proyecto->modalidad !== ModalidadProyecto::Interna && $orden !== null
            && $actor->can('view', $proyecto) && $orden->proceso_id !== null
            && app(FacultadesContractuales::class)->tiene($actor, (int) $orden->area_id,
                (int) $orden->proceso_id, FacultadContractual::Gestor);
    }

    public function update(User $actor, Contrato $contrato): bool
    {
        return $contrato->estado !== EstadoContrato::Cancelado
            && $contrato->estado !== EstadoContrato::Terminado
            && $this->create($actor, $contrato->proyecto);
    }

    public function documentar(User $actor, Contrato $contrato): bool
    {
        return $this->update($actor, $contrato);
    }

    public function decidir(User $actor, Contrato $contrato): bool
    {
        $orden = $contrato->proyecto->operacion;

        return $this->view($actor, $contrato) && $orden !== null && $orden->proceso_id !== null
            && app(FacultadesContractuales::class)->tiene($actor, (int) $orden->area_id,
                (int) $orden->proceso_id, FacultadContractual::Responsable);
    }

    public function descargar(User $actor, Contrato $contrato): bool
    {
        return $this->view($actor, $contrato);
    }
}
