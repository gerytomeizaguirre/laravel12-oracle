<?php

namespace App\Http\Requests\Tickets;

use Illuminate\Foundation\Http\FormRequest;

class ProponerResolucionSolicitud extends FormRequest
{
    protected $errorBag = 'resolucion';

    public function authorize(): bool
    {
        return $this->user()?->can('proponerResolucion', $this->route('ticket')) ?? false;
    }

    protected function prepareForValidation(): void
    {
        foreach (['solucion', 'resultado', 'observaciones'] as $campo) {
            if (is_string($this->input($campo))) {
                $this->merge([$campo => trim($this->input($campo))]);
            }
        }
    }

    public function rules(): array
    {
        return [
            'version' => ['required', 'integer', 'min:1'],
            'token_envio' => ['required', 'uuid'],
            'solucion' => ['required', 'string', 'min:10', 'max:5000'],
            'resultado' => ['required', 'string', 'min:5', 'max:2000'],
            'observaciones' => ['nullable', 'string', 'max:5000'],
            // Pertenencia al ticket comprobada en ProponerResolucionTicket con el ticket bloqueado.
            'evidencias' => ['nullable', 'array', 'max:20'],
            'evidencias.*' => ['integer', 'min:1', 'distinct'],
            'ticket_id' => ['prohibited'], 'propuesta_por_id' => ['prohibited'],
            'estado' => ['prohibited'], 'recepcion_orden_id' => ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return [
            'solucion.required' => 'Describe la solución aplicada.',
            'solucion.min' => 'Describe la solución con al menos 10 caracteres.',
            'resultado.required' => 'Indica el resultado de la atención.',
            'resultado.min' => 'Describe el resultado con al menos 5 caracteres.',
            'evidencias.max' => 'Cita como máximo 20 evidencias.',
        ];
    }
}
