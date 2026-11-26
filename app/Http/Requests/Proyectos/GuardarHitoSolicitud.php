<?php

namespace App\Http\Requests\Proyectos;

use Illuminate\Foundation\Http\FormRequest;

/** M8.3: alta (POST, con token de envío) o edición (PUT, con versión y motivo opcional) de un hito. */
class GuardarHitoSolicitud extends FormRequest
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
            'descripcion' => ['nullable', 'string', 'max:5000'],
            'resultado_esperado' => ['required', 'string', 'min:10', 'max:5000'],
            'fecha_inicio' => ['required', 'date_format:Y-m-d'],
            'fecha_fin' => ['required', 'date_format:Y-m-d', 'after_or_equal:fecha_inicio'],
            'orden' => ['nullable', 'integer', 'min:1', 'max:999'],
            'token_envio' => $edicion ? ['prohibited'] : ['required', 'uuid'],
            'version' => $edicion ? ['required', 'integer', 'min:1'] : ['prohibited'],
            'motivo' => ['nullable', 'string', 'max:1000'],
            'proyecto_id' => ['prohibited'], 'codigo' => ['prohibited'], 'secuencia' => ['prohibited'], 'estado' => ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return [
            'nombre.required' => 'Indica el nombre del hito.',
            'resultado_esperado.required' => 'Describe el resultado esperado del hito.',
            'resultado_esperado.min' => 'Describe el resultado esperado con al menos 10 caracteres.',
            'fecha_fin.after_or_equal' => 'La finalización del hito no puede ser anterior a su inicio.',
        ];
    }

    public function datos(): array
    {
        $datos = $this->validated();
        $datos['orden'] = isset($datos['orden']) ? (int) $datos['orden'] : null;

        return $datos;
    }
}
