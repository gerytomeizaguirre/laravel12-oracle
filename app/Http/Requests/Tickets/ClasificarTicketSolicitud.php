<?php

namespace App\Http\Requests\Tickets;

use App\Enums\Prioridad;
use App\Enums\TipoTicket;
use App\Models\Ticket;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ClasificarTicketSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        return $this->route('ticket') instanceof Ticket && $this->user()->can('classify', $this->route('ticket'));
    }

    public function rules(): array
    {
        return [
            'tipo' => ['required', Rule::enum(TipoTicket::class)],
            'prioridad' => ['required', Rule::enum(Prioridad::class)],
            'version' => ['required', 'integer', 'min:1'],
            'estado' => ['prohibited'], 'clasificado_por_id' => ['prohibited'],
        ];
    }
}
