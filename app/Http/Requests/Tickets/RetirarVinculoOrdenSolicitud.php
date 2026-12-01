<?php

namespace App\Http\Requests\Tickets;

use App\Models\Ticket;
use Illuminate\Foundation\Http\FormRequest;

/** B-13: retirada con motivo de la asociación vigente de un ticket con una orden general o preventiva. */
class RetirarVinculoOrdenSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        $ticket = $this->route('ticket');
        $orden = $ticket instanceof Ticket ? $ticket->ordenVigente?->operacion : null;

        return $orden !== null && $this->user()->can('vincularOrden', [$ticket, $orden]);
    }

    public function rules(): array
    {
        return ['version' => ['required', 'integer', 'min:1'], 'motivo' => ['required', 'string', 'min:10', 'max:2000']];
    }
}
