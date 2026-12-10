<?php

namespace App\Http\Requests\Mantenimientos;

use Illuminate\Foundation\Http\FormRequest;

class ActualizarTareaTrabajoSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('tarea')) ?? false;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('descripcion'))) {
            $this->merge(['descripcion' => trim($this->input('descripcion'))]);
        }
        if (is_string($this->input('periodo_texto'))) {
            $this->merge(['periodo_texto' => trim($this->input('periodo_texto'))]);
        }
        if (is_string($this->input('costo_contratacion'))) {
            $this->merge(['costo_contratacion' => str_replace([',', ' '], '', trim($this->input('costo_contratacion')))]);
        }
        // En proyectos la empresa no se cambia desde «Editar» (su formulario no la envía): se valida con la que ya tiene,
        // para poder corregir el monto de una tarea de contratista.
        $tarea = $this->route('tarea');
        if ($tarea?->proyecto_infraestructura_id !== null && $tarea->ejecutor === 'contratista' && $this->input('contratista_id') === null) {
            $this->merge(['contratista_id' => $tarea->contratista_id]);
        }
    }

    public function rules(): array
    {
        return [
            'descripcion' => ['required', 'string', 'min:3', 'max:255'],
            'fecha_prevista' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01'],
            // Cambiar el contenedor o el responsable no se hace aquí.
            'mantenimiento_id' => ['prohibited'], 'proyecto_infraestructura_id' => ['prohibited'], 'responsable_id' => ['prohibited'],
            ...GuardarTareaTrabajoSolicitud::reglasEjecucion(),
        ];
    }

    public function messages(): array
    {
        return GuardarTareaTrabajoSolicitud::mensajesEjecucion();
    }

    public function attributes(): array
    {
        return ['descripcion' => 'tarea', 'fecha_prevista' => 'fecha prevista'];
    }
}
