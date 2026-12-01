<?php

namespace App\Http\Requests\Tickets;

use Illuminate\Foundation\Http\FormRequest;

/** B-19: la facultad (solicitante, plazo y orden) la comprueba SolicitarReaperturaTicket con el ticket bloqueado. */
class SolicitarReaperturaSolicitud extends FormRequest
{
    protected $errorBag = 'reapertura_solicitante';

    public function authorize(): bool
    {
        return $this->user()?->can('view', $this->route('ticket')) ?? false;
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
            'token_envio' => ['required', 'uuid'],
            'motivo' => ['required', 'string', 'min:10', 'max:2000'],
            'ticket_id' => ['prohibited'], 'solicitada_por_id' => ['prohibited'], 'estado' => ['prohibited'],
            'origen' => ['prohibited'], 'verificacion_ticket_id' => ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return [
            'motivo.required' => 'Indica por qué no estás conforme con el cierre.',
            'motivo.min' => 'Explica por qué no estás conforme con al menos 10 caracteres.',
        ];
    }
}
