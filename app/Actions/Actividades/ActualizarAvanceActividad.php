<?php

namespace App\Actions\Actividades;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoOperacion;
use App\Models\Actividad;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Avance manual 0–100: solo cuando la actividad no tiene tareas vigentes (con tareas se calcula). */
class ActualizarAvanceActividad
{
    public function __construct(
        private RegistrarAuditoria $auditoria,
        private BloquearActividad $bloquear,
    ) {}

    public function ejecutar(User $actor, Actividad $actividad, int $avance): Actividad
    {
        return DB::transaction(function () use ($actor, $actividad, $avance) {
            $actividad = ($this->bloquear)($actividad);
            Gate::forUser($actor)->authorize('actualizarAvance', $actividad);

            if ($actividad->operacion->estado !== EstadoOperacion::EnEjecucion) {
                throw ValidationException::withMessages(['avance' => 'La operación debe estar en ejecución para registrar avance.']);
            }
            if (! $actividad->usaAvanceManual()) {
                throw ValidationException::withMessages(['avance' => 'Esta actividad tiene tareas: su avance se calcula con las tareas completadas.']);
            }

            $anterior = (int) $actividad->avance_manual;
            if ($anterior === $avance) {
                return $actividad;
            }
            $actividad->forceFill(['avance_manual' => $avance])->save();
            $this->auditoria->registrarActividad('actividad.avance_actualizado', $actividad, $actor, ['avance_manual'], [
                'avance_manual' => ['antes' => $anterior, 'despues' => $avance],
            ]);

            return $actividad;
        });
    }
}
