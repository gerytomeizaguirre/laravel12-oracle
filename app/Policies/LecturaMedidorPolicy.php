<?php

namespace App\Policies;

use App\Enums\EstadoLectura;
use App\Models\Activo;
use App\Models\LecturaMedidor;
use App\Models\Proceso;
use App\Models\User;
use App\Queries\Medicion\FacultadesMedicion;

class LecturaMedidorPolicy
{
    public function __construct(private FacultadesMedicion $facultades) {}

    public function view(User $actor, LecturaMedidor $lectura): bool
    {
        return Activo::query()->visiblePara($actor)->whereKey($lectura->activo_id)->exists();
    }

    /** Cola de revisión: Supervisores con algún proceso a cargo. */
    public function revisarAlguna(User $actor): bool
    {
        return $actor->activo && $actor->idsAreasSupervisadas() !== [];
    }

    /**
     * Valida, rechaza o devuelve: Supervisor del proceso distinto de quien registró la lectura y, si es una corrección,
     * distinto también del autor de la lectura corregida (sin autoaprobación por la cadena de correcciones).
     */
    public function revisar(User $actor, LecturaMedidor $lectura): bool
    {
        return $lectura->estado === EstadoLectura::EnRevision && ! $this->esAutor($actor, $lectura)
            && $this->facultades->supervisorDelProceso($actor, $this->proceso($lectura));
    }

    /**
     * CR-1 (D4-6): una lectura pendiente de revisión independiente no se corrige directamente: primero la revisa otro
     * Supervisor del proceso. Una lectura válida la corrige el Supervisor del proceso; una devuelta, su autor (si
     * conserva la facultad de registrar lecturas del activo) o el Supervisor del proceso.
     */
    public function corregir(User $actor, LecturaMedidor $lectura): bool
    {
        return match ($lectura->estado) {
            EstadoLectura::Valida => $this->facultades->supervisorDelProceso($actor, $this->proceso($lectura)),
            EstadoLectura::Devuelta => $this->facultades->supervisorDelProceso($actor, $this->proceso($lectura))
                || ((int) $lectura->registrado_por_id === $actor->id && ($activo = Activo::query()->find($lectura->activo_id)) !== null
                    && $this->facultades->registraLecturas($actor, $activo)),
            default => false,
        };
    }

    private function esAutor(User $actor, LecturaMedidor $lectura): bool
    {
        if ((int) $lectura->registrado_por_id === $actor->id) {
            return true;
        }

        return $lectura->corrige_lectura_id !== null
            && (int) LecturaMedidor::query()->whereKey($lectura->corrige_lectura_id)->value('registrado_por_id') === $actor->id;
    }

    private function proceso(LecturaMedidor $lectura): ?Proceso
    {
        return Proceso::query()->find(Activo::query()->whereKey($lectura->activo_id)->value('proceso_id'));
    }
}
