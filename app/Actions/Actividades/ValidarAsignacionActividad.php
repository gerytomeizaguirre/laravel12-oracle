<?php

namespace App\Actions\Actividades;

use App\Enums\EstadoTarea;
use App\Enums\Rol;
use App\Models\Actividad;
use App\Models\Operacion;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Reglas de asignación y calendario que dependen de otras filas; se ejecutan dentro de la
 * transacción, con la operación ya bloqueada, para decidir sobre datos vigentes.
 */
class ValidarAsignacionActividad
{
    /** Responsable: cuenta activa con rol Operador cuya área principal es la de la operación. */
    public function responsable(Operacion $operacion, int $responsableId): void
    {
        $usuario = User::query()->lockForUpdate()->find($responsableId);

        if ($usuario === null || $usuario->rol !== Rol::Operador->value || ! $usuario->activo) {
            throw ValidationException::withMessages(['responsable_id' => 'El responsable debe ser una cuenta activa con rol de operador.']);
        }
        if ((int) $usuario->area_id !== (int) $operacion->area_id) {
            throw ValidationException::withMessages(['responsable_id' => 'El responsable debe pertenecer al área de la operación ('.$operacion->area->etiqueta().').']);
        }
        // M5.2: en una orden con proceso, el operador debe estar asignado a ese proceso (F1.1: acceso explícito).
        if ($operacion->proceso_id !== null && ! $usuario->tieneProcesoAsignado((int) $operacion->proceso_id)) {
            throw ValidationException::withMessages(['responsable_id' => 'El responsable debe tener acceso asignado al proceso de la orden.']);
        }
    }

    /** Las fechas de la actividad deben quedar dentro del período de su operación. */
    public function fechasEnOperacion(Operacion $operacion, string $inicio, string $limite): void
    {
        $desde = $operacion->fecha_inicio->format('Y-m-d');
        $hasta = $operacion->fecha_limite->format('Y-m-d');
        $periodo = $operacion->fecha_inicio->format('d/m/Y').' – '.$operacion->fecha_limite->format('d/m/Y');

        $errores = array_filter([
            'fecha_inicio' => $inicio < $desde ? "La actividad no puede comenzar antes que su operación ($periodo)." : null,
            'fecha_limite' => $limite > $hasta ? "La actividad no puede terminar después que su operación ($periodo)." : null,
        ]);
        if ($errores !== []) {
            throw ValidationException::withMessages($errores);
        }
    }

    /** Las fechas de una tarea deben quedar dentro del período de su actividad. */
    public function fechasEnActividad(Actividad $actividad, string $inicio, string $limite): void
    {
        $periodo = $actividad->fecha_inicio->format('d/m/Y').' – '.$actividad->fecha_limite->format('d/m/Y');
        $errores = array_filter([
            'fecha_inicio' => $inicio < $actividad->fecha_inicio->format('Y-m-d') ? "La tarea no puede comenzar antes que su actividad ($periodo)." : null,
            'fecha_limite' => $limite > $actividad->fecha_limite->format('Y-m-d') ? "La tarea no puede terminar después que su actividad ($periodo)." : null,
        ]);
        if ($errores !== []) {
            throw ValidationException::withMessages($errores);
        }
    }

    /** Al reprogramar una actividad, sus tareas no canceladas deben seguir dentro del nuevo período. */
    public function tareasDentroDe(Actividad $actividad, string $inicio, string $limite): void
    {
        $fuera = $actividad->tareas()->where('estado', '!=', EstadoTarea::Cancelada->value)
            ->where(fn ($q) => $q->where('fecha_inicio', '<', $inicio)->orWhere('fecha_limite', '>', $limite))
            ->lockForUpdate()->orderBy('orden')->pluck('titulo');

        if ($fuera->isNotEmpty()) {
            throw ValidationException::withMessages([
                'fecha_limite' => 'Hay tareas fuera del nuevo período: '.$fuera->take(5)->implode(', ').($fuera->count() > 5 ? '…' : '')
                    .'. Ajusta o cancela esas tareas antes de reprogramar la actividad.',
            ]);
        }
    }
}
