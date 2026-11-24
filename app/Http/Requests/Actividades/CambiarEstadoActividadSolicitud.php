<?php

namespace App\Http\Requests\Actividades;

use App\Enums\EstadoActividad;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CambiarEstadoActividadSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        // La facultad concreta (iniciar, completar o cancelar) se comprueba en la acción con la fila bloqueada.
        return $this->user()?->can('view', $this->route('actividad')) ?? false;
    }

    public function rules(): array
    {
        return [
            'estado' => ['required', 'string', Rule::in(EstadoActividad::valores())],
            'motivo' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return ['estado.in' => 'El estado solicitado no es válido.'];
    }

    public function destino(): EstadoActividad
    {
        return EstadoActividad::from($this->validated('estado'));
    }

    public function motivo(): ?string
    {
        return $this->validated('motivo');
    }
}
