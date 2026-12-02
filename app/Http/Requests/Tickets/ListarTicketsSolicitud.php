<?php

namespace App\Http\Requests\Tickets;

use App\Enums\EstadoTicket;
use App\Enums\Prioridad;
use App\Enums\TipoTicket;
use App\Models\Ticket;
use App\Queries\Tickets\BandejaTickets;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListarTicketsSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Ticket::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],
            'proceso_id' => ['nullable', 'integer', 'min:1'],
            'tipo' => ['nullable', Rule::enum(TipoTicket::class)],
            'prioridad' => ['nullable', Rule::enum(Prioridad::class)],
            'estado' => ['nullable', Rule::enum(EstadoTicket::class)],
            'responsable_id' => ['nullable', 'integer', 'min:1'],
            'vista' => ['nullable', Rule::in(['mios', 'asignados'])],
            'bandeja' => ['nullable', Rule::in(BandejaTickets::FILTROS)],
        ];
    }
}
