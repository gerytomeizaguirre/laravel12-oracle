<?php

namespace App\Http\Requests\Recursos;

use Illuminate\Foundation\Http\FormRequest;

/**
 * M9.3: entrega de una reserva. La fecha efectiva la fija el servidor (no se acepta del navegador) y el
 * receptor se revalida en la acción con ResponsablesReserva.
 */
class EntregarReservaSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('gestiona', $this->route('recurso')) ?? false;
    }

    public function rules(): array
    {
        return [
            'receptor_id' => ['required', 'integer'],
            'observaciones' => ['nullable', 'string', 'max:1000'],
            'token_envio' => ['required', 'uuid'],
            'reserva_id' => ['nullable', 'integer'],
            // La fecha y el actor salen del servidor y de la sesión.
            'activada_at' => ['prohibited'],
            'ocurrido_at' => ['prohibited'],
            'actor_id' => ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return [
            'receptor_id.required' => 'Selecciona quién recibe el recurso.',
            'receptor_id.integer' => 'Selecciona un receptor válido.',
            'token_envio.*' => 'El formulario no es válido o expiró. Actualiza la página.',
            'activada_at.prohibited' => 'La fecha de entrega la registra el servidor.',
            'ocurrido_at.prohibited' => 'La fecha de entrega la registra el servidor.',
            'actor_id.prohibited' => 'Quien registra la entrega es la cuenta en sesión.',
        ];
    }

    /** @return array{receptor_id: int, observaciones: ?string, token_envio: string} */
    public function datos(): array
    {
        return ['receptor_id' => (int) $this->validated('receptor_id'), 'observaciones' => $this->validated('observaciones'),
            'token_envio' => (string) $this->validated('token_envio')];
    }
}
