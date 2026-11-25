<?php

namespace App\Http\Requests\Tickets;

use App\Models\Ticket;
use Illuminate\Foundation\Http\FormRequest;

class AsignarTicketSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        return $this->route('ticket') instanceof Ticket && $this->user()->can('assign', $this->route('ticket'));
    }

    public function rules(): array
    {
        return [
            'responsable_id' => ['required', 'integer', 'min:1'],
            'version' => ['required', 'integer', 'min:1'],
            'motivo' => ['nullable', 'string', 'max:1000'],
            'estado' => ['prohibited'], 'asignado_por_id' => ['prohibited'],
        ];
    }
}
