<?php

namespace App\Http\Requests\Actividades;

use Illuminate\Foundation\Http\FormRequest;

/** Alta y edición de una tarea; usa la bolsa de errores «tarea» para no mezclarse con otros formularios. */
class GuardarTareaSolicitud extends FormRequest
{
    protected $errorBag = 'tarea';

    public function authorize(): bool
    {
        return $this->user()?->can('gestionarTareas', $this->route('actividad')) ?? false;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('titulo'))) {
            $this->merge(['titulo' => trim($this->input('titulo'))]);
        }
    }

    public function rules(): array
    {
        return [
            'titulo' => ['required', 'string', 'min:3', 'max:150'],
            'fecha_inicio' => ['required', 'date_format:Y-m-d'],
            'fecha_limite' => ['required', 'date_format:Y-m-d', 'after_or_equal:fecha_inicio'],
            'estado' => ['prohibited'],
            'orden' => ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return ['fecha_limite.after_or_equal' => 'La fecha límite debe ser igual o posterior a la fecha de inicio.'];
    }

    /** @return array{titulo: string, fecha_inicio: string, fecha_limite: string} */
    public function datos(): array
    {
        return [
            'titulo' => $this->validated('titulo'),
            'fecha_inicio' => $this->validated('fecha_inicio'),
            'fecha_limite' => $this->validated('fecha_limite'),
        ];
    }
}
