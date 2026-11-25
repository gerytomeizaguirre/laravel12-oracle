<?php

namespace App\Actions\Operaciones;

use App\Enums\EstadoActividad;
use App\Enums\Rol;
use App\Models\Operacion;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * M5.3 (RF-039): condiciones para enviar una orden a autorización. Revalida sobre los datos vigentes lo
 * que pudo cambiar desde que se planificó (cuentas desactivadas, accesos revocados, catálogos inactivos):
 * - período coherente y actividades dentro de él;
 * - al menos una actividad vigente;
 * - supervisor activo, a cargo del área y, con proceso, con acceso asignado;
 * - responsables activos, del área y, con proceso, con acceso asignado;
 * - área, proceso, subárea y activo habilitados.
 *
 * Modalidad de ejecución y costo estimado no se exigen: dependen de D-06 y D-04/D-05.
 */
class VerificarPlanificacion
{
    /** @return list<string> motivos que impiden solicitar la autorización; vacío si la planificación es válida. */
    public function incumplimientos(Operacion $operacion): array
    {
        // Consultas propias: no reutilizar relaciones ya cargadas con otras columnas (la ficha carga el supervisor sin rol).
        $area = $operacion->area()->first(['id', 'activo']);
        $proceso = $operacion->proceso_id === null ? null : $operacion->proceso()->first(['id', 'activo']);
        $subarea = $operacion->subarea_id === null ? null : $operacion->subarea()->first(['id', 'activo']);
        $activo = $operacion->activo_id === null ? null : $operacion->activo()->first(['id', 'activo']);
        $desde = $operacion->fecha_inicio->format('Y-m-d');
        $hasta = $operacion->fecha_limite->format('Y-m-d');
        $motivos = [];

        if ($desde > $hasta) {
            $motivos[] = 'la fecha límite de la orden es anterior a su fecha de inicio.';
        }
        if (! $area?->activo) {
            $motivos[] = 'el área responsable está inactiva.';
        }
        if ($operacion->proceso_id !== null && ! $proceso?->activo) {
            $motivos[] = 'el proceso de la orden está inactivo.';
        }
        if ($operacion->subarea_id !== null && ! $subarea?->activo) {
            $motivos[] = 'la subárea de la orden está inactiva.';
        }
        if ($operacion->activo_id !== null && ! $activo?->activo) {
            $motivos[] = 'el activo de la orden está inhabilitado.';
        }

        $supervisor = $operacion->supervisor()->first(['id', 'name', 'rol', 'activo']);
        if ($supervisor === null || ! $supervisor->activo || $supervisor->rol !== Rol::Supervisor->value || ! $supervisor->supervisaArea((int) $operacion->area_id)) {
            $motivos[] = 'el supervisor a cargo debe ser una cuenta activa con rol de supervisor asignada al área.';
        } elseif ($operacion->proceso_id !== null && ! $supervisor->tieneProcesoAsignado((int) $operacion->proceso_id)) {
            $motivos[] = 'el supervisor a cargo no tiene acceso asignado al proceso de la orden.';
        }

        $actividades = $operacion->actividades()->where('estado', '!=', EstadoActividad::Cancelada->value)
            ->with('responsable:id,name,rol,activo,area_id')->orderBy('id')->get(['id', 'codigo', 'responsable_id', 'fecha_inicio', 'fecha_limite']);
        if ($actividades->isEmpty()) {
            $motivos[] = 'debe tener al menos una actividad vigente con responsable y fechas.';
        }
        foreach ($actividades as $actividad) {
            if ($actividad->fecha_inicio->format('Y-m-d') < $desde || $actividad->fecha_limite->format('Y-m-d') > $hasta) {
                $motivos[] = "la actividad {$actividad->codigo} queda fuera del período de la orden.";
            }
            if (! $this->responsableValido($operacion, $actividad->responsable)) {
                $motivos[] = "el responsable de la actividad {$actividad->codigo} debe ser un operador activo del área"
                    .($operacion->proceso_id !== null ? ' con acceso al proceso.' : '.');
            }
        }

        return $motivos;
    }

    /** @throws ValidationException */
    public function verificar(Operacion $operacion): void
    {
        $motivos = $this->incumplimientos($operacion);
        if ($motivos !== []) {
            throw ValidationException::withMessages([
                'autorizacion' => 'La planificación no está lista para solicitar autorización: '.implode(' ', array_map('ucfirst', $motivos)),
            ]);
        }
    }

    private function responsableValido(Operacion $operacion, ?User $responsable): bool
    {
        return $responsable !== null && $responsable->activo && $responsable->rol === Rol::Operador->value
            && (int) $responsable->area_id === (int) $operacion->area_id
            && ($operacion->proceso_id === null || $responsable->tieneProcesoAsignado((int) $operacion->proceso_id));
    }
}
