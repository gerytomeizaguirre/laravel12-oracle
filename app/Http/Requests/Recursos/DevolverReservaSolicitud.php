<?php

namespace App\Http\Requests\Recursos;

use Illuminate\Foundation\Http\FormRequest;

/**
 * M9.3: devolución total o parcial. Quien registra (sesión) es quien recibe la devolución; `responsable_id`
 * es quien devuelve. La cantidad pendiente y el responsable se revalidan en la acción con la reserva bloqueada.
 */
class DevolverReservaSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('gestiona', $this->route('recurso')) ?? false;
    }

    public function rules(): array
    {
        return [
            'cantidad' => ['required', 'integer', 'min:1', 'max:'.GuardarRecursoSolicitud::CANTIDAD_MAXIMA],
            'responsable_id' => ['required', 'integer'],
            'observaciones' => ['nullable', 'string', 'max:1000'],
            'token_envio' => ['required', 'uuid'],
            'reserva_id' => ['nullable', 'integer'],
            'liberada_at' => ['prohibited'],
            'ocurrido_at' => ['prohibited'],
            'actor_id' => ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return [
            'cantidad.required' => 'Indica cuántas unidades se devuelven.',
            'cantidad.integer' => 'La cantidad debe ser un número entero de unidades.',
            'cantidad.min' => 'Indica cuántas unidades se devuelven (al menos 1).',
            'responsable_id.required' => 'Selecciona quién devuelve el recurso.',
            'responsable_id.integer' => 'Selecciona un responsable válido.',
            'token_envio.*' => 'El formulario no es válido o expiró. Actualiza la página.',
            'liberada_at.prohibited' => 'La fecha de devolución la registra el servidor.',
            'ocurrido_at.prohibited' => 'La fecha de devolución la registra el servidor.',
            'actor_id.prohibited' => 'Quien recibe la devolución es la cuenta en sesión.',
        ];
    }

    /** @return array{cantidad: int, responsable_id: int, observaciones: ?string, token_envio: string} */
    public function datos(): array
    {
        return ['cantidad' => (int) $this->validated('cantidad'), 'responsable_id' => (int) $this->validated('responsable_id'),
            'observaciones' => $this->validated('observaciones'), 'token_envio' => (string) $this->validated('token_envio')];
    }
}
