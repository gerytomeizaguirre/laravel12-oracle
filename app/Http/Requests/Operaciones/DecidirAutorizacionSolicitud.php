<?php

namespace App\Http\Requests\Operaciones;

use App\Enums\EstadoSolicitudAutorizacion;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Separación de funciones, vigencia de la solicitud y huella se validan en DecidirAutorizacion con filas bloqueadas. */
class DecidirAutorizacionSolicitud extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge(['_formulario' => 'autorizacion']);
    }

    public function authorize(): bool
    {
        return $this->user()?->can('decidirAutorizacion', $this->route('operacion')) ?? false;
    }

    public function rules(): array
    {
        $decisiones = array_map(fn (EstadoSolicitudAutorizacion $e) => $e->value, EstadoSolicitudAutorizacion::decisiones());

        return [
            'decision' => ['required', 'string', Rule::in($decisiones)],
            'motivo' => [Rule::requiredIf(fn () => in_array($this->input('decision'), ['rechazada', 'devuelta'], true)), 'nullable', 'string', 'min:5', 'max:2000'],
            'decidida_por_id' => ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return [
            'motivo.required' => 'Indica el motivo para devolver o rechazar la solicitud (al menos 5 caracteres).',
            'decision.required' => 'Elige aprobar, devolver o rechazar.',
            'decision.in' => 'Elige aprobar, devolver o rechazar.',
        ];
    }

    public function attributes(): array
    {
        return ['decision' => 'decisión', 'motivo' => 'motivo'];
    }

    public function decision(): EstadoSolicitudAutorizacion
    {
        return EstadoSolicitudAutorizacion::from($this->validated('decision'));
    }

    public function motivo(): ?string
    {
        return $this->validated('motivo');
    }
}
