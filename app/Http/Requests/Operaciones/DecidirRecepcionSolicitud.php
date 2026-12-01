<?php

namespace App\Http\Requests\Operaciones;

use App\Enums\EstadoRecepcion;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** M5.4: separación de funciones, vigencia de la recepción y huella del trabajo se validan en DecidirRecepcion. */
class DecidirRecepcionSolicitud extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge(['_formulario' => 'recepcion']);
    }

    public function authorize(): bool
    {
        return $this->user()?->can('revisarRecepcion', $this->route('operacion')) ?? false;
    }

    public function rules(): array
    {
        $decisiones = array_map(fn (EstadoRecepcion $e) => $e->value, EstadoRecepcion::decisiones());

        return [
            'decision' => ['required', 'string', Rule::in($decisiones)],
            'motivo' => [Rule::requiredIf(fn () => in_array($this->input('decision'), ['devuelta', 'rechazada'], true)), 'nullable', 'string', 'min:5', 'max:2000'],
            'declara_sin_incidencias' => ['accepted_if:decision,conforme'],
            'decidida_por_id' => ['prohibited'], 'huella_decision' => ['prohibited'],
            // B-11: el revisor y la copia de independencia salen de la sesión y de la orden, nunca del formulario.
            'revisor_id' => ['prohibited'], 'independencia' => ['prohibited'], 'observaciones_decision' => ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return [
            'motivo.required' => 'Indica el motivo para devolver o rechazar la recepción (al menos 5 caracteres).',
            'motivo.min' => 'Indica el motivo para devolver o rechazar la recepción (al menos 5 caracteres).',
            'decision.required' => 'Elige conforme, devolver para corrección o rechazar.',
            'decision.in' => 'Elige conforme, devolver para corrección o rechazar.',
            'declara_sin_incidencias.accepted_if' => 'Para declarar la recepción conforme debes confirmar expresamente que no hay incidencias pendientes.',
        ];
    }

    public function attributes(): array
    {
        return ['decision' => 'decisión', 'motivo' => 'motivo'];
    }

    public function decision(): EstadoRecepcion
    {
        return EstadoRecepcion::from($this->validated('decision'));
    }

    public function motivo(): ?string
    {
        return $this->validated('motivo');
    }

    public function declaraSinIncidencias(): bool
    {
        return filter_var($this->validated('declara_sin_incidencias') ?? false, FILTER_VALIDATE_BOOLEAN);
    }
}
