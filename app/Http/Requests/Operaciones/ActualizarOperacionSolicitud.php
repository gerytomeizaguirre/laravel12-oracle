<?php

namespace App\Http\Requests\Operaciones;

use Illuminate\Validation\Rule;

class ActualizarOperacionSolicitud extends GuardarOperacionSolicitud
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('operacion')) ?? false;
    }

    public function rules(): array
    {
        return [
            // El área solo se envía (y solo puede cambiar) en borrador; ActualizarOperacion lo impone.
            'area_id' => ['sometimes', 'required', 'integer', Rule::exists('areas', 'id')->where('activo', true)],
            // Obligatorio solo si cambian las fechas en ejecución o en revisión; ActualizarOperacion lo impone.
            'motivo_reprogramacion' => ['nullable', 'string', 'max:1000'],
            ...$this->reglasComunes(),
        ];
    }

    public function motivoReprogramacion(): ?string
    {
        $motivo = trim((string) $this->validated('motivo_reprogramacion'));

        return $motivo === '' ? null : $motivo;
    }
}
