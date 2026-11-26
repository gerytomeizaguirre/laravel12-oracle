<?php

namespace App\Http\Requests\Proyectos;

use App\Models\Proyecto;
use App\Models\Ticket;
use Illuminate\Foundation\Http\FormRequest;

class VincularTicketProyectoSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        $ticket = $this->route('ticket');
        $proyecto = Proyecto::query()->find($this->input('proyecto_id'));

        return $ticket instanceof Ticket && $proyecto !== null
            && $this->user()->can('vincularProyecto', [$ticket, $proyecto]);
    }

    public function rules(): array
    {
        return [
            'proyecto_id' => ['required', 'integer', 'min:1'],
            'version' => ['required', 'integer', 'min:1'],
            'token_envio' => ['required', 'uuid'],
            'motivo' => ['nullable', 'string', 'max:2000'],
            'ticket_id' => ['prohibited'], 'actor_id' => ['prohibited'],
        ];
    }
}
