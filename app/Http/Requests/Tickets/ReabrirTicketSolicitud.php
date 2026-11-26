<?php

namespace App\Http\Requests\Tickets;

use Illuminate\Foundation\Http\FormRequest;

class ReabrirTicketSolicitud extends FormRequest
{
    protected $errorBag = 'reapertura';

    public function authorize(): bool
    {
        return $this->user()?->can('reabrirResolucion', $this->route('ticket')) ?? false;
    }

    public function rules(): array
    {
        return ['version' => ['required', 'integer', 'min:1'], 'motivo' => ['required', 'string', 'min:5', 'max:2000']];
    }

    public function messages(): array
    {
        return ['motivo.required' => 'Indica el motivo de la reapertura.', 'motivo.min' => 'Explica la reapertura con al menos cinco caracteres.'];
    }
}
