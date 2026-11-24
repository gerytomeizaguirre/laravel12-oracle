<?php

namespace App\Http\Requests\Actividades;

/** La operación de una actividad no cambia después del alta; las tareas se gestionan en el detalle. */
class ActualizarActividadSolicitud extends GuardarActividadSolicitud
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('actividad')) ?? false;
    }

    public function rules(): array
    {
        return [
            'operacion_id' => ['prohibited'],
            'tareas' => ['prohibited'],
            // Obligatorio solo si cambian las fechas en ejecución; ActualizarActividad lo impone.
            'motivo_reprogramacion' => ['nullable', 'string', 'max:1000'],
            ...$this->reglasComunes(),
        ];
    }

    public function motivoReprogramacion(): ?string
    {
        $motivo = trim((string) $this->validated('motivo_reprogramacion'));

        return $motivo === '' ? null : $motivo;
    }

    public function messages(): array
    {
        return parent::messages() + [
            'operacion_id.prohibited' => 'La operación de una actividad no puede cambiarse.',
        ];
    }
}
