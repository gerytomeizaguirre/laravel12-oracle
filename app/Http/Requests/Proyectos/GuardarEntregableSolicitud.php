<?php

namespace App\Http\Requests\Proyectos;

use App\Enums\TipoEjecucion;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** M8.3: alta (POST) o edición (PUT) de un entregable. Estados de conformidad (aceptado, rechazado…) no existen aquí. */
class GuardarEntregableSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        return true; // ProyectoPolicy::planificar se evalúa en el controlador y otra vez en la acción con filas bloqueadas.
    }

    public function rules(): array
    {
        $edicion = $this->isMethod('put');

        return [
            'nombre' => ['required', 'string', 'min:3', 'max:150'],
            'descripcion' => ['required', 'string', 'min:10', 'max:5000'],
            'criterio_aceptacion' => ['required', 'string', 'min:10', 'max:5000'],
            'fecha_comprometida' => ['required', 'date_format:Y-m-d'],
            'tipo_ejecucion' => ['required', Rule::enum(TipoEjecucion::class)],
            'actividad_id' => ['nullable', 'integer', 'min:1'],
            'token_envio' => $edicion ? ['prohibited'] : ['required', 'uuid'],
            'version' => $edicion ? ['required', 'integer', 'min:1'] : ['prohibited'],
            'motivo' => ['nullable', 'string', 'max:1000'],
            'hito_id' => ['prohibited'], 'proyecto_id' => ['prohibited'], 'codigo' => ['prohibited'], 'estado' => ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return [
            'nombre.required' => 'Indica el nombre del entregable.',
            'descripcion.required' => 'Describe el resultado verificable del entregable.',
            'descripcion.min' => 'Describe el resultado verificable con al menos 10 caracteres.',
            'criterio_aceptacion.required' => 'Indica el criterio de aceptación con el que se verificará el entregable.',
            'criterio_aceptacion.min' => 'El criterio de aceptación debe tener al menos 10 caracteres.',
            'tipo_ejecucion.required' => 'Indica qué parte ejecuta el entregable.',
        ];
    }

    public function datos(): array
    {
        $datos = $this->validated();
        $datos['actividad_id'] = isset($datos['actividad_id']) ? (int) $datos['actividad_id'] : null;

        return $datos;
    }
}
