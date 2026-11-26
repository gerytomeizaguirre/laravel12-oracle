<?php

namespace App\Policies;

use App\Enums\EstadoContrato;
use App\Enums\ModalidadProyecto;
use App\Models\Contrato;
use App\Models\Proyecto;
use App\Models\User;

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
        return $actor->tienePermiso('contratos.gestionar')
            && $proyecto->modalidad !== ModalidadProyecto::Interna
            && $actor->can('update', $proyecto);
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

    public function descargar(User $actor, Contrato $contrato): bool
    {
        return $this->view($actor, $contrato);
    }
}
