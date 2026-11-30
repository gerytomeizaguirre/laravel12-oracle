<?php

namespace App\Policies;

use App\Enums\Rol;
use App\Models\Activo;
use App\Models\Medidor;
use App\Models\User;
use App\Queries\Medicion\FacultadesMedicion;

/** Fase 4: medidores de un activo. La consulta sigue la visibilidad del activo (proceso asignado). */
class MedidorPolicy
{
    public function __construct(private FacultadesMedicion $facultades) {}

    public function view(User $actor, Medidor $medidor): bool
    {
        return Activo::query()->visiblePara($actor)->whereKey($medidor->activo_id)->exists();
    }

    public function crearEn(User $actor, Activo $activo): bool
    {
        return $activo->activo && Activo::query()->visiblePara($actor)->whereKey($activo->id)->exists()
            && $this->facultades->gestionaMedidores($actor, $activo->proceso);
    }

    public function update(User $actor, Medidor $medidor): bool
    {
        return $this->view($actor, $medidor) && $this->facultades->gestionaMedidores($actor, $medidor->activoMedido->proceso);
    }

    /** Sustitución o reinicio: hecho operativo que solo registra el Supervisor del proceso. */
    public function sustituir(User $actor, Medidor $medidor): bool
    {
        return $medidor->activo && $actor->rolDefinido() === Rol::Supervisor
            && $this->facultades->supervisorDelProceso($actor, $medidor->activoMedido->proceso);
    }

    public function registrarLectura(User $actor, Medidor $medidor): bool
    {
        return $medidor->activo && $this->facultades->registraLecturas($actor, $medidor->activoMedido);
    }
}
