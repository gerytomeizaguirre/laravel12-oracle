<?php

namespace App\Http\Requests\Tickets;

use App\Models\Ticket;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DecidirRectificacionSolicitud extends FormRequest
{
    protected $errorBag = 'decision_rectificacion';

    public function authorize(): bool
    {
        return $this->route('ticket') instanceof Ticket
            && $this->user()->can('decidirRectificacion', $this->route('ticket'));
    }

    public function rules(): array
    {
        return [
            'version' => ['required', 'integer', 'min:1'],
            'decision' => ['required', Rule::in(['autorizada', 'rechazada'])],
            'motivo' => ['required', 'string', 'min:10', 'max:2000'],
            'decidida_por_id' => ['prohibited'], 'estado' => ['prohibited'],
        ];
    }
}
