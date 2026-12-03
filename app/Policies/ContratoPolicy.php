<?php

namespace App\Policies;

use App\Enums\EstadoContrato;
use App\Enums\FacultadContractual;
use App\Enums\ModalidadProyecto;
use App\Enums\Rol;
use App\Models\Contrato;
use App\Models\Proyecto;
use App\Models\User;
use App\Queries\Proyectos\FacultadesContractuales;
use App\Support\RevisionAsesor;

class ContratoPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->tienePermiso('contratos.consultar');
    }

    /**
     * Ficha administrativa: código, objeto, estado, vigencia y partes. No incluye valor, alcance, documentos,
     * garantías ni obligaciones (B-23); eso exige verDetalle.
     */
    public function view(User $actor, Contrato $contrato): bool
    {
        return $this->viewAny($actor) && $actor->can('view', $contrato->proyecto);
    }

    /**
     * B-23 (decisiones 3, 5 y 33; DOC-01): valor contractual, alcance, documentos privados (clase contractual_economica),
     * garantías y obligaciones. Solo Supervisor o Auditor que además ven el contrato por su alcance de proceso; el rol
     * Administrador administra la plataforma y no recibe contenido contractual o económico por serlo.
     */
    public function verValores(User $actor): bool
    {
        return $this->viewAny($actor) && (in_array($actor->rolDefinido(), [Rol::Supervisor, Rol::Auditor], true)
            || RevisionAsesor::administrador($actor, 'contratacion'));
    }

    public function verDetalle(User $actor, Contrato $contrato): bool
    {
        return $this->verValores($actor) && $this->view($actor, $contrato);
    }

    public function verObligaciones(User $actor, Contrato $contrato): bool
    {
        return $this->verDetalle($actor, $contrato);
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
        return $this->verDetalle($actor, $contrato);
    }
}
