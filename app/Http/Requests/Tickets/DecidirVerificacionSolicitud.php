<?php

namespace App\Http\Requests\Tickets;

use App\Enums\DecisionVerificacionTicket;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DecidirVerificacionSolicitud extends FormRequest
{
    protected $errorBag = 'verificacion';

    public function authorize(): bool
    {
        return $this->user()?->can('verificarResolucion', $this->route('ticket')) ?? false;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('motivo'))) {
            $this->merge(['motivo' => trim($this->input('motivo'))]);
        }
    }

    public function rules(): array
    {
        return [
            'version' => ['required', 'integer', 'min:1'],
            'decision' => ['required', Rule::enum(DecisionVerificacionTicket::class)],
            'motivo' => ['required_if:decision,devuelta', 'nullable', 'string', 'min:5', 'max:2000'],
            'ticket_id' => ['prohibited'], 'verificada_por_id' => ['prohibited'],
            'recepcion_orden_id' => ['prohibited'], 'huella_recepcion' => ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return [
            'decision.required' => 'Selecciona la decisión de verificación.',
            'decision.enum' => 'La decisión debe ser conforme o devuelta.',
            'motivo.required_if' => 'Indica el motivo de la devolución.',
            'motivo.min' => 'Explica la devolución con al menos cinco caracteres.',
        ];
    }
}
