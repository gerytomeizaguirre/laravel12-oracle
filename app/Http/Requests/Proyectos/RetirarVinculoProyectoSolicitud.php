<?php

namespace App\Http\Requests\Proyectos;

use App\Models\Ticket;
use Illuminate\Foundation\Http\FormRequest;

class RetirarVinculoProyectoSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        $ticket = $this->route('ticket');
        $proyecto = $ticket instanceof Ticket ? $ticket->proyectoVigente?->proyecto : null;

        return $proyecto !== null && $this->user()->can('vincularProyecto', [$ticket, $proyecto]);
    }

    public function rules(): array
    {
        return ['version' => ['required', 'integer', 'min:1'], 'motivo' => ['required', 'string', 'min:10', 'max:2000']];
    }
}
