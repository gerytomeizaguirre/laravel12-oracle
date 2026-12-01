<?php

namespace App\Http\Requests\Tickets;

use App\Models\Operacion;
use App\Models\Ticket;
use Illuminate\Foundation\Http\FormRequest;

/** B-13: asociación de un ticket con una orden general o preventiva; el actor sale de la sesión. */
class VincularTicketOrdenSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        $ticket = $this->route('ticket');
        $orden = Operacion::query()->find($this->integer('operacion_id'));

        return $ticket instanceof Ticket && $orden !== null && $this->user()->can('vincularOrden', [$ticket, $orden]);
    }

    public function rules(): array
    {
        return [
            'operacion_id' => ['required', 'integer', 'min:1'],
            'version' => ['required', 'integer', 'min:1'],
            'token_envio' => ['required', 'uuid'],
            'motivo' => ['nullable', 'string', 'max:2000'],
            'ticket_id' => ['prohibited'], 'actor_id' => ['prohibited'], 'tipo_orden' => ['prohibited'], 'vinculado_por_id' => ['prohibited'],
        ];
    }

    /** @return array{operacion_id: int, version: int, token_envio: string, motivo: ?string} */
    public function datos(): array
    {
        return ['operacion_id' => (int) $this->validated('operacion_id'), 'version' => (int) $this->validated('version'),
            'token_envio' => (string) $this->validated('token_envio'), 'motivo' => $this->validated('motivo')];
    }
}
